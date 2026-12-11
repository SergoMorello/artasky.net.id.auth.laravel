<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Докатывает поля профиля на базы, где artaid_accounts создана ранней версией пакета.
 * На новой установке все колонки уже есть в миграции создания, и здесь ничего не меняется.
 */
return new class extends Migration
{
	/** Колонка => определение, в порядке после roles. */
	private function columns(): array
	{
		return [
			'name' => fn (Blueprint $table) => $table->string('name')->nullable(),
			'avatar' => fn (Blueprint $table) => $table->string('avatar', 2048)->nullable(),
			'avatar_thumbhash' => fn (Blueprint $table) => $table->string('avatar_thumbhash')->nullable(),
			'surname' => fn (Blueprint $table) => $table->string('surname')->nullable(),
			'patronymic' => fn (Blueprint $table) => $table->string('patronymic')->nullable(),
			'phone' => fn (Blueprint $table) => $table->string('phone')->nullable(),
			'denied_reason' => fn (Blueprint $table) => $table->string('denied_reason')->nullable(),
			'version' => fn (Blueprint $table) => $table->unsignedBigInteger('version')->nullable(),
		];
	}

	public function up(): void
	{
		$missing = array_filter($this->columns(), fn (string $column) => ! Schema::hasColumn('artaid_accounts', $column), ARRAY_FILTER_USE_KEY);
		if ($missing) {
			Schema::table('artaid_accounts', function (Blueprint $table) use ($missing) {
				foreach ($missing as $define) {
					$define($table);
				}
			});
		}

		if (isset($missing['name'])) {
			$this->copyNames();
		}
	}

	public function down(): void
	{
		// Колонки остаются: на новой установке они принадлежат миграции создания таблицы.
	}

	/**
	 * Заполняет копию имени из users, чтобы не ждать следующего входа пользователя.
	 */
	private function copyNames(): void
	{
		$column = config('artaid.attributes.name');
		$users = new (config('auth.providers.users.model'));
		if (! $column || ! Schema::hasColumn($users->getTable(), $column)) {
			return;
		}

		DB::table('artaid_accounts')->orderBy('id')->select(['id', 'user_id'])->chunkById(500, function ($accounts) use ($users, $column) {
			$names = DB::table($users->getTable())->whereIn($users->getKeyName(), $accounts->pluck('user_id'))
				->pluck($column, $users->getKeyName());
			foreach ($accounts as $account) {
				DB::table('artaid_accounts')->where('id', $account->id)->update(['name' => $names[$account->user_id] ?? null]);
			}
		});
	}
};
