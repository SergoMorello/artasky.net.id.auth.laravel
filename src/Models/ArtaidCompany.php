<?php

namespace Artaskynet\Id\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Компания из ARTA SKYnet ID, в которой работает кто-то из пользователей сайта.
 * Ключ — UUID компании в ID. Данные приходят вместе с данными сотрудников: при входе и в уведомлениях ID.
 *
 * @property string $id UUID компании в ID
 * @property string $name
 * @property string|null $legal_form
 * @property string|null $logo абсолютная ссылка на логотип в ID
 * @property string|null $owner_artaid_id UUID владельца в ID
 */
class ArtaidCompany extends Model
{
	use HasUuids;

	public const ROLE_OWNER = 'owner';

	public const ROLE_ADMIN = 'admin';

	public const ROLE_EMPLOYEE = 'employee';

	protected $fillable = ['id', 'name', 'legal_form', 'logo', 'owner_artaid_id'];

	/**
	 * Учётки пользователей сайта, которые работают в компании, с ролью и должностью.
	 */
	public function accounts(): BelongsToMany
	{
		return $this->belongsToMany(ArtaidAccount::class, 'artaid_company_members')
			->withPivot(['role', 'position'])
			->withTimestamps();
	}
}
