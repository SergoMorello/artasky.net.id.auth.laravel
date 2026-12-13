<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Статус проверки и реквизиты компаний из ID. Свои компании владелец получает и до проверки,
 * а реквизиты нужны сайту для документов (счёт, договор).
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::table('artaid_companies', function (Blueprint $table) {
			// Раньше ID присылал только подтверждённые компании: прежние записи такими и остаются.
			$table->string('status', 16)->default('approved')->after('name');
			$table->string('rejection_reason', 1000)->nullable()->after('status');
			$table->string('website')->nullable();
			$table->string('phone', 64)->nullable();
			$table->string('inn', 32)->nullable();
			$table->string('kpp', 32)->nullable();
			$table->string('ogrn', 32)->nullable();
			$table->string('legal_address')->nullable();
			$table->string('bank_name')->nullable();
			$table->string('bik', 32)->nullable();
			$table->string('bank_account', 32)->nullable();
			$table->string('correspondent_account', 32)->nullable();
		});
	}

	public function down(): void
	{
		Schema::table('artaid_companies', function (Blueprint $table) {
			$table->dropColumn([
				'status', 'rejection_reason', 'website', 'phone', 'inn', 'kpp', 'ogrn',
				'legal_address', 'bank_name', 'bik', 'bank_account', 'correspondent_account',
			]);
		});
	}
};
