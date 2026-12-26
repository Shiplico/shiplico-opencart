<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Reads the messages of Shiplico.
 *
 * @see https://www.standardwebhooks.com/
 */
class Webhook {
	public const EVENTS = ['label.created', 'label.cancelled', DeliveryModes::EVENT];

	/** The largest age of a message, in seconds. */
	private const TOLERANCE = 300;

	/**
	 * Checks the signature and the age of a message.
	 *
	 * @param array<string, mixed> $server The headers, as PHP names them
	 */
	public static function isSigned(string $secret, array $server, string $body): bool {
		$timestamp = (string)($server['HTTP_WEBHOOK_TIMESTAMP'] ?? '');
		$key = base64_decode(substr($secret, strlen('whsec_')), true);

		if (!$key || !ctype_digit($timestamp) || abs(time() - (int)$timestamp) > self::TOLERANCE) {
			return false;
		}

		$expected = 'v1,' . base64_encode(hash_hmac('sha256', ($server['HTTP_WEBHOOK_ID'] ?? '') . '.' . $timestamp . '.' . $body, $key, true));

		foreach (explode(' ', (string)($server['HTTP_WEBHOOK_SIGNATURE'] ?? '')) as $signature) {
			if (hash_equals($expected, $signature)) {
				return true;
			}
		}

		return false;
	}
}
