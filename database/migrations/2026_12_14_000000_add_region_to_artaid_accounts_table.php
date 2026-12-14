<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Код региона пользователя в ID (RU, US…): по нему виджет выбирает формат телефона.
 * Заполнится при следующем входе или уведомлении от ID.
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::table('artaid_accounts', function (Blueprint $table) {
			$table->string('region', 8)->nullable()->after('phone');
		});
	}

	public function down(): void
	{
		Schema::table('artaid_accounts', function (Blueprint $table) {
			$table->dropColumn('region');
		});
	}
};
