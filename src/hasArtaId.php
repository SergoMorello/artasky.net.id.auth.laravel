<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Jobs\PushUserToArtaid;
use Artaskynet\Id\Models\ArtaidAccount;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

trait hasArtaId
{
    use HasFactory, Notifiable, HasApiTokens;

	/**
	 * Пока true, изменения не отправляются в ID: так пакет сохраняет данные, пришедшие из ID.
	 */
	protected static bool $artaidPushPaused = false;

	// Имена boot/initialize должны повторять имя трейта с учётом регистра (hasArtaId):
	// с Laravel 12 Model::bootTraits() сравнивает их строго.
	public static function boothasArtaId(): void
	{
		static::updated(function (self $user) {
			if (! static::$artaidPushPaused && config('artaid.push', true) && $user->artaidPushableChanges()) {
				PushUserToArtaid::dispatch($user);
			}
		});
	}

	public function initializehasArtaId(): void
    {
        $this->addObservableEvents([
			'registred',
			'authorized'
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
			config('artaid.attributes', []),
			array_flip(config('artaid.editable', []))
		);
	}

	/**
	 * Текущие значения редактируемых полей в формате ID.
	 */
	public function artaidPayload(): array
	{
		return array_map(fn (string $column) => $this->getAttribute($column), static::artaidEditableColumns());
	}

	public function artaidAccount(): HasOne
	{
		return $this->hasOne(ArtaidAccount::class, 'user_id');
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

	protected function artaidPushableChanges(): bool
	{
		return array_intersect(static::artaidEditableColumns(), array_keys($this->getChanges()))
			&& $this->artaidAccount()->exists();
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

    public function isAdmin() {
        return $this->admin ? true : false;
    }
}
