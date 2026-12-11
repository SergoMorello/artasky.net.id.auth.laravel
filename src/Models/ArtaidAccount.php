<?php

namespace Artaskynet\Id\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Связь локального пользователя сайта с учёткой в ARTA SKYnet ID.
 *
 * @property string $artaid_id UUID пользователя в ID
 * @property array|null $roles роли пользователя в ID на момент последней синхронизации
 * @property string|null $avatar абсолютная ссылка на аватарку в ID
 * @property string|null $avatar_thumbhash ThumbHash аватарки в base64
 */
class ArtaidAccount extends Model
{
	protected $fillable = ['artaid_id', 'roles', 'avatar', 'avatar_thumbhash', 'synced_at'];

	protected $casts = [
		'roles' => 'array',
		'synced_at' => 'datetime',
	];

	public function user(): BelongsTo
	{
		return $this->belongsTo(config('auth.providers.users.model'));
	}
}
