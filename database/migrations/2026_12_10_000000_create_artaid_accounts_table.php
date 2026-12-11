<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	public function up(): void
	{
		$users = new (config('auth.providers.users.model'));

		Schema::create('artaid_accounts', function (Blueprint $table) use ($users) {
			$table->id();

			// Тип ключа повторяет ключ локальной таблицы пользователей: у сайтов он бывает и числом, и UUID.
			$userId = $users->getKeyType() === 'int'
				? $table->foreignId('user_id')
				: $table->foreignUuid('user_id');
			$userId->unique()->constrained($users->getTable(), $users->getKeyName())->cascadeOnDelete();

			$table->uuid('artaid_id')->unique();
			$table->json('roles')->nullable();
			// Абсолютная ссылка на аватарку в ID и её ThumbHash (base64) для заглушки, пока картинка грузится.
			$table->string('avatar', 2048)->nullable();
			$table->string('avatar_thumbhash')->nullable();
			// Имя из ID: копия колонки users, чтобы все данные пользователя из ID были в этой таблице.
			$table->string('name')->nullable();
			// Поля профиля ID, которые сайт может менять сам (last_name, middle_name, phone).
			$table->string('surname')->nullable();
			$table->string('patronymic')->nullable();
			$table->string('phone')->nullable();
			// Причина, по которой ID закрыл пользователю вход на сайты; null — доступ открыт.
			$table->string('denied_reason')->nullable();
			// Версия данных из ID (микросекунды): уведомления старше уже принятых данных отбрасываются.
			$table->unsignedBigInteger('version')->nullable();
			$table->timestamp('synced_at')->nullable();
			$table->timestamps();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('artaid_accounts');
	}
};
