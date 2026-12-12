<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Кто из пользователей сайта в какой компании ID и с какой ролью (owner, admin, employee).
 * Список компаний пользователя целиком заменяется при каждой синхронизации с ID.
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::create('artaid_company_members', function (Blueprint $table) {
			$table->foreignId('artaid_account_id')->constrained('artaid_accounts')->cascadeOnDelete();
			$table->foreignUuid('artaid_company_id')->constrained('artaid_companies')->cascadeOnDelete();
			$table->string('role', 32);
			// Должность в компании, как её назвали в ID; у владельца нет.
			$table->string('position')->nullable();
			$table->timestamps();

			$table->primary(['artaid_account_id', 'artaid_company_id']);
			$table->index('artaid_company_id');
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('artaid_company_members');
	}
};
