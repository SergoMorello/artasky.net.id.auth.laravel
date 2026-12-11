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
			$table->timestamp('synced_at')->nullable();
			$table->timestamps();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('artaid_accounts');
	}
};
