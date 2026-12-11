<?php

return [

	// Адрес ARTA SKYnet ID.
	'url' => env('ARTAID_URL', 'https://id.artasky.net'),

	// UUID сайта из карточки сайта в ID. По нему виджет открывает форму входа: передайте его
	// фронтенду вместе с url любым способом (Blade, props Inertia, маршрут с настройками, конфиг сборки SPA).
	'site_id' => env('ARTAID_SITE_ID'),

	// Сервисный ключ сайта (sk_…), только для сервера: показывается в ID при добавлении сайта, новый
	// выпускается в карточке сайта («Выпустить новый ключ») или командой `php artisan sites:key {site}`.
	'service_key' => env('ARTAID_SERVICE_KEY'),

	// Маршрут, на который фронтенд сайта отправляет код со страницы /auth/{code}.
	'route' => env('ARTAID_ROUTE', '/auth'),
	'middleware' => [],

	// Связь локального пользователя с учёткой в ID хранится в таблице artaid_accounts
	// (миграция пакета), таблица users не меняется.

	// Поле из ID => колонка локальной таблицы users. Эти поля перезаписываются при каждом входе:
	// учёткой управляет ID, локальная копия только отражает её.
	'attributes' => [
		'email' => 'email',
		'name' => 'name',
		'last_name' => 'surname',
		'middle_name' => 'patronymic',
		'phone' => 'phone',
		'is_admin' => 'admin',
	],

	// Поля ID, которые сайт может менять сам: при изменении этих колонок локального пользователя
	// (событие updated) пакет отправляет их в ID задачей PushUserToArtaid после коммита транзакции.
	// Почта, пароль и роли меняются только в ID.
	'editable' => ['name', 'last_name', 'middle_name', 'phone'],
	'push' => env('ARTAID_PUSH', true),

	'timeout' => 10,

];
