<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
	public function up(): void
	{
		Schema::table('artaid_accounts', function (Blueprint $table) {
			// Абсолютная ссылка на аватарку в ID; null, если её нет.
			$table->string('avatar', 2048)->nullable()->after('roles');
			// ThumbHash аватарки (base64) для размытой заглушки, пока картинка грузится.
			$table->string('avatar_thumbhash')->nullable()->after('avatar');
		});
	}

	public function down(): void
	{
		Schema::table('artaid_accounts', function (Blueprint $table) {
			$table->dropColumn(['avatar', 'avatar_thumbhash']);
		});
	}
};
