<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Models\ArtaidAccount;
use Artaskynet\Id\Models\ArtaidCompany;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Перенос данных пользователя из ARTA SKYnet ID в локальную копию: при входе и по служебным уведомлениям ID.
 */
class ArtaidUserSync
{
	/** Номера из реквизитов компании: столбцы под них короче. */
	private const SHORT_DETAILS = ['inn', 'kpp', 'ogrn', 'bik', 'bank_account', 'correspondent_account'];

	/**
	 * Данные пользователя из ID пригодны для синхронизации.
	 */
	public static function valid(mixed $remote): bool
	{
		return is_array($remote) && is_string($remote['id'] ?? null) && is_string($remote['email'] ?? null);
	}

	/**
	 * Причина закрытого доступа из поля access данных ID или null. Без явного allowed: true доступ считается закрытым.
	 */
	public static function denial(mixed $access): ?string
	{
		if (is_array($access) && ($access['allowed'] ?? null) === true) {
			return null;
		}

		$reason = is_array($access) ? ($access['reason'] ?? null) : null;

		return is_string($reason) && $reason !== '' ? $reason : 'Вход на сайт для вашей учётной записи закрыт в ARTA SKYnet ID.';
	}

	/**
	 * Находит или создаёт локальную копию и перезаписывает управляемые поля данными из ID.
	 *
	 * @throws ConflictHttpException почта принадлежит другому связанному пользователю
	 * @throws AccessDeniedHttpException сайт не пускает пользователя (artaidSignInDenial)
	 */
	public function signIn(array $remote): Model
	{
		return $this->transaction(function () use ($remote) {
			$account = $this->account($remote['id']);
			$user = $this->resolve($account, $remote['email']) ?? new ($this->model());

			if ($user->exists && $denial = $user->artaidSignInDenial()) {
				throw new AccessDeniedHttpException($denial);
			}

			$created = ! $user->exists;
			// ID выдал код входа, значит, доступ открыт.
			$this->apply($user, $remote, ['denied_reason' => null]);

			DB::afterCommit(fn () => $created ? $user->fireRegistredEvent() : $user->fireAuthorizedEvent());

			return $user;
		});
	}

	/**
	 * Применяет служебное уведомление ID к уже связанной копии. Если доступ закрыт, отзывает токены пользователя.
	 *
	 * @param  string|null  $denial  причина закрытого доступа или null
	 * @return Model|null пользователь или null, если он не связан с сайтом или уведомление устарело
	 *
	 * @throws ConflictHttpException новая почта принадлежит другому пользователю сайта
	 */
	public function update(array $remote, ?string $denial): ?Model
	{
		return $this->transaction(function () use ($remote, $denial) {
			$account = $this->account($remote['id']);
			if (! $account || $this->stale($account, $remote)) {
				return null;
			}

			$user = $this->users()->lockForUpdate()->find($account->user_id);
			if (! $user) {
				return null;
			}

			$revoked = $denial !== null && $account->denied_reason === null;
			$access = [
				'denied_reason' => $denial === null ? null : Str::limit($denial, 250),
				'version' => is_int($remote['version'] ?? null) ? $remote['version'] : null,
				'synced_at' => now(),
			];

			try {
				$this->resolve($account, $remote['email']);
				$this->apply($user, $remote, $access);
			} catch (ConflictHttpException $exception) {
				// Закрытие доступа применяется и тогда, когда данные профиля принять нельзя.
				if ($denial === null) {
					throw $exception;
				}
				$account->update($access);
				$user->setRelation('artaidAccount', $account);
			}

			if ($denial !== null) {
				$user->tokens()->delete();
			}
			if ($revoked) {
				DB::afterCommit(fn () => $user->fireRevokedEvent());
			}

			return $user;
		});
	}

	/**
	 * @return class-string<Model>
	 */
	private function model(): string
	{
		return config('auth.providers.users.model');
	}

	/**
	 * Запрос пользователей, включая удалённых мягко: такой пользователь остаётся связан со своей учёткой ID.
	 */
	private function users(): Builder
	{
		$model = $this->model();
		$query = $model::query();

		return in_array(SoftDeletes::class, class_uses_recursive($model), true) ? $query->withTrashed() : $query;
	}

	private function transaction(Closure $callback): mixed
	{
		return DB::transaction($callback, 3);
	}

	private function account(string $artaidId): ?ArtaidAccount
	{
		return ArtaidAccount::where('artaid_id', $artaidId)->lockForUpdate()->first();
	}

	/**
	 * Пользователь, связанный с учёткой, или (для старых записей) ещё не связанный владелец почты.
	 */
	private function resolve(?ArtaidAccount $account, string $email): ?Model
	{
		$user = $account ? $this->users()->lockForUpdate()->find($account->user_id) : null;
		$emailOwner = $this->users()->where(config('artaid.attributes.email', 'email'), $email)->lockForUpdate()->first();

		if ($emailOwner && ($user ? ! $user->is($emailOwner) : $emailOwner->artaidAccount()->exists())) {
			throw new ConflictHttpException('Эта почта уже связана с другой учётной записью. Обратитесь к администратору сайта.');
		}

		return $user ?? $emailOwner;
	}

	/**
	 * Уведомление собрано раньше данных, которые сайт уже принял.
	 */
	private function stale(ArtaidAccount $account, array $remote): bool
	{
		$version = $remote['version'] ?? null;

		return is_int($version) && $account->version !== null && $version <= $account->version;
	}

	private function apply(Model $user, array $remote, array $extra): void
	{
		foreach (array_diff_key(config('artaid.attributes', []), ArtaidAccount::PROFILE_COLUMNS) as $field => $column) {
			if (array_key_exists($field, $remote)) {
				$user->setAttribute($column, $remote[$field]);
			}
		}

		if (! $user->exists && ! $user->getAttribute('password')) {
			// Пароль локальной копии не используется: вход только через ID.
			$user->setAttribute('password', Hash::make(Str::random(64)));
		}

		// Данные пришли из ID: защита полей ID на эту запись не распространяется.
		$user::asArtaidSync(fn () => $user->save());

		$avatar = $this->imageUrl($remote['avatar'] ?? null);
		$attributes = [
			'artaid_id' => $remote['id'],
			'roles' => $remote['roles'] ?? null,
			'avatar' => $avatar,
			'avatar_thumbhash' => $avatar ? $this->thumbhash($remote['avatar_thumbhash'] ?? null) : null,
			'version' => is_int($remote['version'] ?? null) ? $remote['version'] : null,
			'synced_at' => now(),
			...$extra,
		];
		foreach (ArtaidAccount::PROFILE_COLUMNS as $field => $column) {
			if (array_key_exists($field, $remote)) {
				$attributes[$column] = $remote[$field];
			}
		}
		if (array_key_exists('name', $remote)) {
			$attributes['name'] = $remote['name'];
		}
		if (array_key_exists('region', $remote)) {
			$attributes['region'] = is_string($remote['region']) && $remote['region'] !== '' ? Str::limit($remote['region'], 8, '') : null;
		}

		$account = $user->artaidAccount()->updateOrCreate([], $attributes);
		if (array_key_exists('companies', $remote) && is_array($remote['companies'])) {
			$this->syncCompanies($account, $remote['companies']);
		}

		// Ответ сериализует пользователя: связь должна отражать только что сохранённые данные.
		$user->setRelation('artaidAccount', $account);

		DB::afterCommit(fn () => $user->fireSyncedEvent());
	}

	/**
	 * Заменяет компании учётки теми, что прислал ID, и обновляет данные каждой: их присылают все её сотрудники.
	 * Записи без UUID или названия пропускаются.
	 */
	private function syncCompanies(ArtaidAccount $account, array $companies): void
	{
		$roles = [ArtaidCompany::ROLE_OWNER, ArtaidCompany::ROLE_ADMIN, ArtaidCompany::ROLE_EMPLOYEE];
		$members = [];

		foreach ($companies as $company) {
			if (! is_array($company) || ! $this->uuid($company['id'] ?? null) || ! is_string($company['name'] ?? null)) {
				continue;
			}

			$details = [];
			foreach (ArtaidCompany::DETAILS as $field) {
				$details[$field] = $this->text($company[$field] ?? null, in_array($field, self::SHORT_DETAILS, true) ? 32 : 250);
			}
			$status = $company['status'] ?? null;
			ArtaidCompany::updateOrCreate(['id' => $company['id']], [
				...$details,
				'name' => Str::limit($company['name'], 250, ''),
				'logo' => $this->imageUrl($company['logo'] ?? null),
				'owner_artaid_id' => $this->uuid($company['owner_id'] ?? null) ? $company['owner_id'] : null,
				// Старый ID статус не присылал: он отдавал только подтверждённые компании.
				'status' => in_array($status, ArtaidCompany::STATUSES, true) ? $status : ArtaidCompany::STATUS_APPROVED,
				'rejection_reason' => $this->text($company['rejection_reason'] ?? null, 1000),
			]);

			$position = $company['position'] ?? null;
			$members[$company['id']] = [
				'role' => in_array($company['role'] ?? null, $roles, true) ? $company['role'] : ArtaidCompany::ROLE_EMPLOYEE,
				'position' => is_array($position) && is_string($position['name'] ?? null) ? Str::limit($position['name'], 250, '') : null,
			];
		}

		$account->companies()->sync($members);
		$account->unsetRelation('companies');
	}

	/**
	 * Строка из ID, обрезанная по длине столбца, или null для пустого и не строкового значения.
	 */
	private function text(mixed $value, int $limit): ?string
	{
		return is_string($value) && $value !== '' ? Str::limit($value, $limit, '') : null;
	}

	private function uuid(mixed $value): bool
	{
		return is_string($value) && Str::isUuid($value);
	}

	/**
	 * Ссылка на картинку из ID (аватарку, логотип компании), если это абсолютный http(s)-адрес: её выводят в src
	 * картинки на сайте, поэтому другие схемы (javascript:, data:) и относительные пути отбрасываются.
	 */
	private function imageUrl(mixed $url): ?string
	{
		if (! is_string($url) || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)) {
			return null;
		}

		return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) ? $url : null;
	}

	/**
	 * ThumbHash аватарки в base64 (обычном или URL-safe) или null.
	 */
	private function thumbhash(mixed $hash): ?string
	{
		return is_string($hash) && preg_match('#\A[A-Za-z0-9+/_-]{5,252}={0,2}\z#', $hash) ? $hash : null;
	}
}
