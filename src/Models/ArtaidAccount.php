<?php

namespace Artaskynet\Id\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Связь локального пользователя сайта с учёткой в ARTA SKYnet ID.
 *
 * @property string $artaid_id UUID пользователя в ID
 * @property array|null $roles роли пользователя в ID на момент последней синхронизации
 * @property string|null $name имя из ID (копия колонки имени в users)
 * @property string|null $avatar абсолютная ссылка на аватарку в ID
 * @property string|null $avatar_thumbhash ThumbHash аватарки в base64
 * @property string|null $denied_reason причина, по которой ID закрыл вход на сайты; null — доступ открыт
 * @property int|null $version версия последних принятых данных из ID (микросекунды)
 */
class ArtaidAccount extends Model
{
	/** Поле API ID => колонка связанной учётки. */
	public const PROFILE_COLUMNS = [
		'last_name' => 'surname',
		'middle_name' => 'patronymic',
		'phone' => 'phone',
	];

	protected $fillable = [
		'artaid_id', 'roles', 'name', 'avatar', 'avatar_thumbhash', 'surname', 'patronymic', 'phone',
		'region', 'denied_reason', 'version', 'synced_at',
	];

	protected $casts = [
		'roles' => 'array',
		'version' => 'integer',
		'synced_at' => 'datetime',
	];

	public function user(): BelongsTo
	{
		return $this->belongsTo(config('auth.providers.users.model'));
	}

	/**
	 * Компании ID, которыми пользователь владеет или в которых работает, с его ролью и должностью.
	 */
	public function companies(): BelongsToMany
	{
		return $this->belongsToMany(ArtaidCompany::class, 'artaid_company_members')
			->withPivot(['role', 'position'])
			->withTimestamps();
	}
}
