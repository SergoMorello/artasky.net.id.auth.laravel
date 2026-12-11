<?php

namespace Artaskynet\Id;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Служебные уведомления ARTA SKYnet ID: изменились доступ, роли или данные пользователя, который входил на сайт.
 *
 * Подпись: заголовок X-Artaid-Signature: t={unix-время},v1={HMAC-SHA256 от "{t}.{тело}"}, ключ — SHA-256
 * сервисного ключа сайта. Уведомление старше tolerance секунд отклоняется, устаревшее по версии — пропускается.
 */
class ArtaidWebhook extends Controller
{
	public const SIGNATURE_HEADER = 'X-Artaid-Signature';

	public const USER_UPDATED_EVENT = 'user.updated';

	public function __invoke(Request $request, ArtaidUserSync $sync): JsonResponse
	{
		if (! $this->signed($request)) {
			return response()->json(['message' => 'Неверная подпись уведомления.'], 401);
		}

		$remote = $request->json('user');
		if ($request->json('event') !== self::USER_UPDATED_EVENT || ! ArtaidUserSync::valid($remote)) {
			return response()->json(['message' => 'Неизвестное уведомление.'], 422);
		}

		try {
			$user = $sync->update($remote, $this->denial($remote['access'] ?? null));
		} catch (ConflictHttpException $exception) {
			return response()->json(['message' => $exception->getMessage()], 409);
		}

		return response()->json(['status' => $user ? 'updated' : 'skipped']);
	}

	private function signed(Request $request): bool
	{
		$key = (string) config('artaid.service_key');
		if ($key === '' || ! preg_match('/\At=(\d{1,12}),v1=([0-9a-f]{64})\z/', (string) $request->header(self::SIGNATURE_HEADER), $match)) {
			return false;
		}

		if (abs(time() - (int) $match[1]) > (int) config('artaid.webhook.tolerance', 300)) {
			return false;
		}

		$expected = hash_hmac('sha256', $match[1].'.'.$request->getContent(), hash('sha256', $key));

		return hash_equals($expected, $match[2]);
	}

	/**
	 * Причина закрытого доступа или null. Без явного allowed: true доступ считается закрытым.
	 */
	private function denial(mixed $access): ?string
	{
		if (is_array($access) && ($access['allowed'] ?? null) === true) {
			return null;
		}

		$reason = is_array($access) ? ($access['reason'] ?? null) : null;

		return is_string($reason) && $reason !== '' ? $reason : 'Вход на сайт для вашей учётной записи закрыт в ARTA SKYnet ID.';
	}
}
