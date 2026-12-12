<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Компании из ID, в которых работают пользователи сайта. Ключ — UUID компании в ID:
 * таблица только отражает ID и обновляется вместе с данными её сотрудников.
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::create('artaid_companies', function (Blueprint $table) {
			$table->uuid('id')->primary();
			$table->string('name');
			$table->string('legal_form')->nullable();
			// Абсолютная ссылка на логотип в ID.
			$table->string('logo', 2048)->nullable();
			// UUID владельца компании в ID.
			$table->uuid('owner_artaid_id')->nullable();
			$table->timestamps();
		});
	}

	public function down(): void
	{
		Schema::dropIfExists('artaid_companies');
	}
};
