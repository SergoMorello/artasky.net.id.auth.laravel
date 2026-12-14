<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Models\ArtaidAccount;
use Artaskynet\Id\Models\ArtaidCompany;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;
use LogicException;
use RuntimeException;

trait hasArtaId
{
    use HasFactory, Notifiable, HasApiTokens;

	/**
	 * Пока true, пакет сам записывает данные, пришедшие из ID: защита полей ID не срабатывает.
	 */
	protected static bool $artaidSyncing = false;

	// Имена boot/initialize должны повторять имя трейта с учётом регистра (hasArtaId):
	// с Laravel 12 Model::bootTraits() сравнивает их строго.
	public static function boothasArtaId(): void
	{
		// Данные учётки ID меняются только в ID: из виджета (ArtaId.profile) или в кабинете ID.
		// Сайт получает их при входе и в уведомлениях, а своя правка разошлась бы с ID при следующей синхронизации.
		static::saving(function (self $user) {
			$columns = array_values(array_intersect(config('artaid.attributes', []), array_keys($user->getDirty())));
			if ($columns && ! static::$artaidSyncing && $user->exists && $user->artaidAccount()->exists()) {
				throw new LogicException(static::artaidManagedMessage($columns));
			}
		});

		static::updated(function (self $user) {
			// Копия имени в artaid_accounts следует за именем из ID.
			$name = config('artaid.attributes.name');
			if ($name && $user->wasChanged($name)) {
				$user->artaidAccount()->update(['name' => $user->getAttribute($name)]);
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
	 * Выполняет $callback как запись данных из ID: так пакет сохраняет то, что пришло при входе и в уведомлениях.
	 */
	public static function asArtaidSync(Closure $callback): mixed
	{
		$syncing = static::$artaidSyncing;
		static::$artaidSyncing = true;

		try {
			return $callback();
		} finally {
			static::$artaidSyncing = $syncing;
		}
	}

	protected static function artaidManagedMessage(array $fields): string
	{
		return 'Поля '.implode(', ', $fields).' пользователя, связанного с ARTA SKYnet ID, меняются только в ID: '
			.'в виджете (ArtaId.profile()) или методами updateArtaidProfile() и updateArtaidAvatar() с ключом пользователя.';
	}

	/**
	 * Фамилия, отчество и телефон хранятся не в users, поэтому стандартная проверка $guarded (по колонкам таблицы)
	 * их отбросила бы. Здесь они проходят ту же проверку $fillable/$guarded по имени поля и попадают в setAttribute.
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

	/**
	 * Фамилия, отчество и телефон связанного с ID пользователя принадлежат ID: запись бросает LogicException.
	 * У пользователя без ID они пишутся в прежние колонки users (surname, patronymic, phone).
	 */
	public function setAttribute($key, $value)
	{
		$field = isset(ArtaidAccount::PROFILE_COLUMNS[$key])
			? $key
			: array_search($key, ArtaidAccount::PROFILE_COLUMNS, true);

		if ($field === false) {
			return parent::setAttribute($key, $value);
		}

		if ($this->exists && $this->artaidAccount) {
			if ($this->artaidAccount->getAttribute(ArtaidAccount::PROFILE_COLUMNS[$field]) === $value) {
				return $this;
			}
			throw new LogicException(static::artaidManagedMessage([$field]));
		}

		return parent::setAttribute(ArtaidAccount::PROFILE_COLUMNS[$field], $value);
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
	 * Меняет профиль пользователя в ID: name, last_name, middle_name, phone (из artaid.editable). ID применяет правку,
	 * а его ответ сразу ложится в локальную копию, как уведомление.
	 *
	 * @param  string  $session  ключ пользователя из виджета (заголовок X-Artaid-Session запроса виджета)
	 *
	 * @throws ArtaidSessionRequired ID не принял ключ пользователя: виджет спросит пароль
	 * @throws ValidationException ID не принял данные, пользователь не связан с ID или ID недоступен
	 */
	public function updateArtaidProfile(array $attributes, string $session): void
	{
		$attributes = Arr::only($attributes, array_intersect(['name', 'last_name', 'middle_name', 'phone'], config('artaid.editable', [])));
		$this->sendToArtaid(
			fn (ArtaidClient $client, string $artaidId) => $client->updateUser($artaidId, $attributes, $session),
			'Чтобы изменить профиль, выйдите и войдите снова через ARTA SKYnet ID.',
		);
	}

	/**
	 * Создаёт в ID компанию, которой будет владеть пользователь. Она уходит на проверку администраторам ID,
	 * но сразу появляется у пользователя со статусом pending: ответ ID применяется как уведомление.
	 *
	 * @param  array<string, mixed>  $attributes  поля из ArtaidCompany::DETAILS; остальные не отправляются
	 * @param  string  $session  ключ пользователя из виджета
	 *
	 * @throws ArtaidSessionRequired ID не принял ключ пользователя
	 * @throws ValidationException ID не принял данные, пользователь не связан с ID или ID недоступен
	 */
	public function createArtaidCompany(array $attributes, string $session): ArtaidCompany
	{
		$response = $this->sendToArtaid(
			fn (ArtaidClient $client, string $artaidId) => $client->createCompany($artaidId, Arr::only($attributes, ArtaidCompany::DETAILS), $session),
			'Чтобы добавить компанию, выйдите и войдите снова через ARTA SKYnet ID.',
		);
		$companyId = $response->json('company.id');
		if (! is_string($companyId)) {
			report(new RuntimeException('ARTA SKYnet ID не вернул созданную компанию.'));
			throw ValidationException::withMessages(['artaid' => 'ARTA SKYnet ID не ответил. Попробуйте позже.']);
		}

		return ArtaidCompany::findOrFail($companyId);
	}

	/**
	 * Загружает в ID новую аватарку пользователя. ID сохраняет её в Files вместо прежней,
	 * а ответ применяется как уведомление: ссылка в artaid_accounts меняется сразу.
	 *
	 * @throws ArtaidSessionRequired ID не принял ключ пользователя
	 * @throws ValidationException ID не принял картинку, пользователь не связан с ID или ID недоступен
	 */
	public function updateArtaidAvatar(UploadedFile $avatar, string $session): void
	{
		$this->sendToArtaid(
			fn (ArtaidClient $client, string $artaidId) => $client->uploadAvatar($artaidId, $avatar, $session),
			'Чтобы сменить фото, выйдите и войдите снова через ARTA SKYnet ID.',
		);
	}

	/**
	 * Запрос к ID от имени пользователя, в ответе которого { user }: свежие данные применяются к локальной копии.
	 * Отказ в ключе пользователя — ArtaidSessionRequired, остальные ошибки ID — ValidationException.
	 */
	private function sendToArtaid(Closure $send, string $relogin): Response
	{
		$artaidId = $this->artaidId();
		if (! $artaidId) {
			throw ValidationException::withMessages(['artaid' => 'Пользователь не связан с учётной записью ARTA SKYnet ID.']);
		}

		try {
			$response = $send(app(ArtaidClient::class), $artaidId);
		} catch (ConnectionException $exception) {
			report($exception);
			throw ValidationException::withMessages(['artaid' => 'ARTA SKYnet ID не отвечает. Попробуйте позже.']);
		}

		if ($response->status() === 403 && $response->json('reason') === ArtaidSessionRequired::REASON) {
			$message = $response->json('message');
			throw is_string($message) && $message !== '' ? new ArtaidSessionRequired($message) : new ArtaidSessionRequired();
		}
		if ($response->status() === 422) {
			$errors = $response->json('errors');
			throw ValidationException::withMessages(is_array($errors) && $errors ? $errors : ['artaid' => (string) $response->json('message')]);
		}
		if (in_array($response->status(), [403, 404], true)) {
			$message = $response->status() === 403 ? $response->json('message') : null;
			throw ValidationException::withMessages(['artaid' => is_string($message) && $message !== '' ? $message : $relogin]);
		}

		$remote = $response->json('user');
		if (! $response->successful() || ! ArtaidUserSync::valid($remote)) {
			report(new RuntimeException('ARTA SKYnet ID не выполнил запрос сайта: HTTP '.$response->status()));
			throw ValidationException::withMessages(['artaid' => 'ARTA SKYnet ID не ответил. Попробуйте позже.']);
		}

		// ID принял правку, значит, доступ открыт: ответ без access не должен отзывать вход.
		$denial = array_key_exists('access', $remote) ? ArtaidUserSync::denial($remote['access']) : null;
		app(ArtaidUserSync::class)->update($remote, $denial);
		$this->unsetRelation('artaidAccount');

		return $response;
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
