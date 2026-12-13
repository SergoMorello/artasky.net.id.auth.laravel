<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Jobs\PushUserToArtaid;
use Artaskynet\Id\Models\ArtaidAccount;
use Artaskynet\Id\Models\ArtaidCompany;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;
use RuntimeException;

trait hasArtaId
{
    use HasFactory, Notifiable, HasApiTokens;

	protected array $artaidProfileChanges = [];

	/**
	 * Пока true, изменения не отправляются в ID: так пакет сохраняет данные, пришедшие из ID.
	 */
	protected static bool $artaidPushPaused = false;

	// Имена boot/initialize должны повторять имя трейта с учётом регистра (hasArtaId):
	// с Laravel 12 Model::bootTraits() сравнивает их строго.
	public static function boothasArtaId(): void
	{
		static::updated(function (self $user) {
			// Копия имени в artaid_accounts следует за правкой имени на сайте.
			$name = config('artaid.attributes.name');
			if ($name && $user->wasChanged($name)) {
				$user->artaidAccount()->update(['name' => $user->getAttribute($name)]);
			}

			$fields = array_keys(array_intersect(static::artaidEditableColumns(), array_keys($user->getChanges())));
			if ($fields && ! static::$artaidPushPaused && config('artaid.push', true) && $user->artaidAccount()->exists()) {
				PushUserToArtaid::dispatch($user->withoutRelations(), $fields);
			}
		});
	}

	public function initializehasArtaId(): void
    {
        $this->addObservableEvents([
			'registred',
			'authorized',
			'revoked',
			'synced',
		]);
    }

	/**
	 * Выполняет $callback, не отправляя изменения пользователей в ID.
	 */
	public static function withoutArtaidPush(Closure $callback): mixed
	{
		$paused = static::$artaidPushPaused;
		static::$artaidPushPaused = true;

		try {
			return $callback();
		} finally {
			static::$artaidPushPaused = $paused;
		}
	}

	/**
	 * Поля ID => колонки users, которые сайт может менять сам.
	 */
	public static function artaidEditableColumns(): array
	{
		return array_intersect_key(
			array_diff_key(config('artaid.attributes', []), ArtaidAccount::PROFILE_COLUMNS),
			array_flip(config('artaid.editable', []))
		);
	}

	/**
	 * Текущие значения редактируемых полей в формате ID.
	 */
	public function artaidPayload(): array
	{
		$payload = array_map(fn (string $column) => $this->getAttribute($column), static::artaidEditableColumns());

		foreach (Arr::only(ArtaidAccount::PROFILE_COLUMNS, config('artaid.editable', [])) as $field => $column) {
			$payload[$field] = $this->artaidAccount?->getAttribute($column);
		}

		return $payload;
	}

	/**
	 * Поля профиля хранятся не в users, поэтому стандартная проверка $guarded (по колонкам таблицы)
	 * их отбросила бы. Здесь они проходят ту же проверку $fillable/$guarded по имени поля.
	 */
	public function fill(array $attributes)
	{
		$fields = [...array_keys(ArtaidAccount::PROFILE_COLUMNS), ...array_values(ArtaidAccount::PROFILE_COLUMNS)];
		parent::fill(Arr::except($attributes, $fields));

		foreach (Arr::only($attributes, $fields) as $field => $value) {
			if ($this->artaidProfileFillable($field)) {
				$this->setAttribute($field, $value);
			} elseif ($this->totallyGuarded() || static::preventsSilentlyDiscardingAttributes()) {
				throw new MassAssignmentException(sprintf(
					'Add [%s] to fillable property to allow mass assignment on [%s].', $field, get_class($this)
				));
			}
		}

		return $this;
	}

	protected function artaidProfileFillable(string $field): bool
	{
		if (static::isUnguarded() || in_array($field, $this->getFillable(), true)) {
			return true;
		}

		$guarded = $this->getGuarded();

		return $this->getFillable() === [] && $guarded !== ['*'] && ! in_array($field, $guarded, true);
	}

	public function setAttribute($key, $value)
	{
		$field = isset(ArtaidAccount::PROFILE_COLUMNS[$key])
			? $key
			: array_search($key, ArtaidAccount::PROFILE_COLUMNS, true);

		if ($field === false) {
			return parent::setAttribute($key, $value);
		}

		$this->artaidProfileChanges[$field] = $value;

		return $this;
	}

	public function save(array $options = [])
	{
		if ($this->artaidProfileChanges === []) {
			return parent::save($options);
		}

		$rules = [
			'last_name' => ['nullable', 'string', 'max:255'],
			'middle_name' => ['nullable', 'string', 'max:255'],
			'phone' => ['nullable', 'string', 'max:64'],
		];
		foreach (array_diff(array_keys($rules), config('artaid.editable', [])) as $field) {
			$rules[$field] = ['missing'];
		}
		$data = Validator::make($this->artaidProfileChanges, $rules)->validate();

		return $this->getConnection()->transaction(function () use ($options, $data) {
			$account = $this->artaidAccount()->lockForUpdate()->first();
			if (! $account) {
				throw ValidationException::withMessages(['artaid' => 'Пользователь не связан с учётной записью ARTA SKYnet ID.']);
			}

			if (! parent::save($options)) {
				return false;
			}

			foreach ($data as $field => $value) {
				$account->setAttribute(ArtaidAccount::PROFILE_COLUMNS[$field], $value);
			}

			$fields = array_keys(array_intersect(ArtaidAccount::PROFILE_COLUMNS, array_keys($account->getDirty())));
			if ($fields && ! $account->save()) {
				throw new RuntimeException('Не удалось сохранить профиль ARTA SKYnet ID.');
			}
			$this->setRelation('artaidAccount', $account);
			$this->artaidProfileChanges = [];

			if ($fields && static::getEventDispatcher() && ! static::$artaidPushPaused && config('artaid.push', true)) {
				PushUserToArtaid::dispatch($this->withoutRelations(), $fields);
			}

			return true;
		});
	}

	public function getSurnameAttribute(?string $value): mixed
	{
		return $this->artaidProfileValue('last_name', $value);
	}

	public function getPatronymicAttribute(?string $value): mixed
	{
		return $this->artaidProfileValue('middle_name', $value);
	}

	public function getPhoneAttribute(?string $value): mixed
	{
		return $this->artaidProfileValue('phone', $value);
	}

	protected function artaidProfileValue(string $field, ?string $legacy): mixed
	{
		if (array_key_exists($field, $this->artaidProfileChanges)) {
			return $this->artaidProfileChanges[$field];
		}

		return $this->artaidAccount
			? $this->artaidAccount->getAttribute(ArtaidAccount::PROFILE_COLUMNS[$field])
			: $legacy;
	}

	public function artaidAccount(): HasOne
	{
		return $this->hasOne(ArtaidAccount::class, 'user_id');
	}

	/**
	 * Почему сайт не пускает пользователя, хотя ID выдал ему код входа, или null.
	 * Переопределите в модели, чтобы учесть локальный бан и другие правила сайта.
	 */
	public function artaidSignInDenial(): ?string
	{
		if (method_exists($this, 'trashed') && $this->trashed()) {
			return 'Учётная запись на этом сайте удалена. Обратитесь к администратору сайта.';
		}

		return null;
	}

	/**
	 * Причина, по которой ID закрыл пользователю вход на сайты, или null, если доступ открыт.
	 * Токены такого пользователя уже отозваны; сессии сайт закрывает сам (событие revoked).
	 */
	public function artaidDenial(): ?string
	{
		return $this->artaidAccount?->denied_reason;
	}

	/**
	 * UUID пользователя в ID или null для чисто локального пользователя.
	 */
	public function artaidId(): ?string
	{
		return $this->artaidAccount?->artaid_id;
	}

	/**
	 * Ссылка на аватарку пользователя в ID на момент последнего входа или null.
	 */
	public function artaidAvatar(): ?string
	{
		return $this->artaidAccount?->avatar;
	}

	/**
	 * ThumbHash аватарки из ID (base64) для заглушки, пока картинка грузится, или null.
	 */
	public function artaidAvatarThumbhash(): ?string
	{
		return $this->artaidAccount?->avatar_thumbhash;
	}

	public function scopeWhereArtaidId(Builder $query, string $artaidId): void
	{
		$query->whereHas('artaidAccount', fn (Builder $account) => $account->where('artaid_id', $artaidId));
	}

	/**
	 * Пользователи, которые владеют одной из компаний ID или работают в ней.
	 *
	 * @param  array<string>  $companyIds  UUID компаний в ID
	 */
	public function scopeInArtaidCompanies(Builder $query, array $companyIds): void
	{
		$query->whereHas('artaidAccount.companies', fn (Builder $companies) => $companies->whereKey($companyIds));
	}

	/**
	 * UUID компаний ID, которыми пользователь владеет или в которых работает, по последним данным из ID.
	 *
	 * @return list<string>
	 */
	public function artaidCompanyIds(): array
	{
		return $this->artaidAccount?->companies()->pluck('artaid_companies.id')->all() ?? [];
	}

	/**
	 * Создаёт в ID компанию, которой будет владеть пользователь. Она уходит на проверку администраторам ID,
	 * но сразу появляется у пользователя со статусом pending: ответ ID применяется как уведомление.
	 *
	 * @param  array<string, mixed>  $attributes  поля из ArtaidCompany::DETAILS; остальные не отправляются
	 *
	 * @throws ValidationException ID не принял данные, пользователь не связан с ID или ID недоступен
	 */
	public function createArtaidCompany(array $attributes): ArtaidCompany
	{
		$artaidId = $this->artaidId();
		if (! $artaidId) {
			throw ValidationException::withMessages(['artaid' => 'Пользователь не связан с учётной записью ARTA SKYnet ID.']);
		}

		try {
			$response = app(ArtaidClient::class)->createCompany($artaidId, Arr::only($attributes, ArtaidCompany::DETAILS));
		} catch (ConnectionException $exception) {
			report($exception);
			throw ValidationException::withMessages(['artaid' => 'ARTA SKYnet ID не отвечает. Попробуйте позже.']);
		}

		if ($response->status() === 422) {
			$errors = $response->json('errors');
			throw ValidationException::withMessages(is_array($errors) && $errors ? $errors : ['artaid' => (string) $response->json('message')]);
		}
		if (in_array($response->status(), [403, 404], true)) {
			$message = $response->status() === 403 ? $response->json('message') : null;
			throw ValidationException::withMessages(['artaid' => is_string($message) && $message !== ''
				? $message
				: 'Чтобы добавить компанию, выйдите и войдите снова через ARTA SKYnet ID.']);
		}

		$remote = $response->json('user');
		$companyId = $response->json('company.id');
		if (! $response->successful() || ! ArtaidUserSync::valid($remote) || ! is_string($companyId)) {
			report(new RuntimeException('ARTA SKYnet ID не создал компанию: HTTP '.$response->status()));
			throw ValidationException::withMessages(['artaid' => 'ARTA SKYnet ID не ответил. Попробуйте позже.']);
		}

		app(ArtaidUserSync::class)->update($remote, ArtaidUserSync::denial($remote['access'] ?? null));
		$this->unsetRelation('artaidAccount');

		return ArtaidCompany::findOrFail($companyId);
	}

	public static function registred(Closure $callback): void
    {
        static::registerModelEvent('registred', $callback);
    }

	public static function authorized(Closure $callback): void
    {
        static::registerModelEvent('authorized', $callback);
    }

	public function fireRegistredEvent(): void
    {
        $this->fireModelEvent('registred', false);
    }

	public function fireAuthorizedEvent(): void
    {
        $this->fireModelEvent('authorized', false);
    }

	/**
	 * ID закрыл пользователю доступ: токены уже удалены.
	 */
	public static function revoked(Closure $callback): void
	{
		static::registerModelEvent('revoked', $callback);
	}

	public function fireRevokedEvent(): void
	{
		$this->fireModelEvent('revoked', false);
	}

	/**
	 * Данные из ID применены к локальной копии: при входе, по уведомлению ID и командой artaid:refresh.
	 * Срабатывает после фиксации транзакции и раньше registred/authorized; компании уже обновлены.
	 */
	public static function synced(Closure $callback): void
	{
		static::registerModelEvent('synced', $callback);
	}

	public function fireSyncedEvent(): void
	{
		$this->fireModelEvent('synced', false);
	}

    public function isAdmin() {
        return $this->admin ? true : false;
    }
}
