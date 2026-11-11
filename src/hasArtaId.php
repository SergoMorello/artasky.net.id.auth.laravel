<?php

namespace Artaskynet\Id;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

trait hasArtaId
{
    use HasFactory, Notifiable, HasApiTokens;

	public function initializeHasArtaId(): void
    {
        $this->addObservableEvents([
			'registred',
			'authorized'
		]);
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
