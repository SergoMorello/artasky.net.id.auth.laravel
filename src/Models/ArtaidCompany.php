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
 * @property string $status pending, approved или rejected: проверка компании администраторами ID
 * @property string|null $rejection_reason почему ID отклонил компанию
 * @property string|null $website
 * @property string|null $phone
 * @property string|null $inn
 * @property string|null $kpp
 * @property string|null $ogrn ОГРН или ОГРНИП
 * @property string|null $legal_address
 * @property string|null $bank_name
 * @property string|null $bik
 * @property string|null $bank_account
 * @property string|null $correspondent_account
 */
class ArtaidCompany extends Model
{
	use HasUuids;

	public const ROLE_OWNER = 'owner';

	public const ROLE_ADMIN = 'admin';

	public const ROLE_EMPLOYEE = 'employee';

	public const STATUS_PENDING = 'pending';

	public const STATUS_APPROVED = 'approved';

	public const STATUS_REJECTED = 'rejected';

	public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED];

	/**
	 * Данные и реквизиты, которые сайт передаёт при создании компании и получает обратно из ID.
	 * Набор реквизитов, который ID требует, зависит от региона владельца и формы (legal_form).
	 */
	public const DETAILS = [
		'name', 'legal_form', 'website', 'phone', 'inn', 'kpp', 'ogrn', 'legal_address',
		'bank_name', 'bik', 'bank_account', 'correspondent_account',
	];

	protected $fillable = [
		'id', 'logo', 'owner_artaid_id', 'status', 'rejection_reason', ...self::DETAILS,
	];

	protected $attributes = ['status' => self::STATUS_APPROVED];

	public function isApproved(): bool
	{
		return $this->status === self::STATUS_APPROVED;
	}

	public function isPending(): bool
	{
		return $this->status === self::STATUS_PENDING;
	}

	public function isRejected(): bool
	{
		return $this->status === self::STATUS_REJECTED;
	}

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
