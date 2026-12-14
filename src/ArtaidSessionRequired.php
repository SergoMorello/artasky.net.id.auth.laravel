<?php

namespace Artaskynet\Id;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * ID не принял ключ пользователя (нет, истёк, отозван, другой пользователь). Ответ 403 с reason: session:
 * виджет спросит пароль от ID, получит новый ключ и повторит запрос.
 */
class ArtaidSessionRequired extends HttpException
{
	public const REASON = 'session';

	public function __construct(string $message = 'Подтвердите вход паролем от ARTA SKYnet ID.')
	{
		parent::__construct(403, $message);
	}

	public function render(): JsonResponse
	{
		return response()->json(['message' => $this->getMessage(), 'reason' => self::REASON], 403);
	}
}
