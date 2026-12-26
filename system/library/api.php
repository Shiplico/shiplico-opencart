<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Calls the API of Shiplico.
 */
class Api {
	private const URL = 'https://api.shiplico.example';

	/**
	 * @param string $key      The key of the shop
	 * @param string $language The language of the explanations, such as "en"
	 */
	public function __construct(private string $key, private string $language = 'en') {
	}

	/**
	 * Creates or updates an order.
	 *
	 * @param array<string, mixed> $order
	 *
	 * @return array<string, mixed>
	 *
	 * @throws ApiException
	 */
	public function sendOrder(int $order_id, array $order): array {
		return $this->request('PUT', 'orders/' . $order_id, $order);
	}

	/**
	 * Gives the open pickup points near an address.
	 *
	 * @param array<string, int|string> $search
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws ApiException
	 */
	public function getPickupPoints(array $search): array {
		return $this->request('GET', 'pickup-points?' . http_build_query($search))['member'] ?? [];
	}

	/**
	 * Gives the delivery modes that the merchant offers at the checkout.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws ApiException
	 */
	public function getDeliveryModes(): array {
		return $this->request('GET', 'delivery-modes')['member'] ?? [];
	}

	/**
	 * Creates an address that receives the events. Only this answer contains the secret.
	 *
	 * @param array<int, string> $events
	 *
	 * @return array<string, mixed>
	 *
	 * @throws ApiException
	 */
	public function createWebhook(string $url, array $events): array {
		return $this->request('POST', 'webhook-endpoints', ['url' => $url, 'events' => $events]);
	}

	/**
	 * Replaces an address that receives the events. A paused address starts again.
	 *
	 * @param array<int, string> $events
	 *
	 * @throws ApiException
	 */
	public function updateWebhook(string $id, string $url, array $events): void {
		$this->request('PUT', 'webhook-endpoints/' . rawurlencode($id), ['url' => $url, 'events' => $events]);
	}

	/**
	 * @throws ApiException
	 */
	public function deleteWebhook(string $id): void {
		$this->request('DELETE', 'webhook-endpoints/' . rawurlencode($id));
	}

	/**
	 * Checks that the key opens a shop.
	 *
	 * @throws ApiException
	 */
	public function check(): void {
		$this->request('GET', 'webhook-endpoints');
	}

	/**
	 * @param array<string, mixed>|null $body
	 *
	 * @return array<string, mixed>
	 *
	 * @throws ApiException
	 */
	private function request(string $method, string $path, ?array $body = null): array {
		$retry_after = 0;

		// The tests define another address in config.php.
		$curl = curl_init((defined('SHIPLICO_API_URL') ? SHIPLICO_API_URL : self::URL) . '/' . $path);

		// cURL does not follow the redirects, so the key never goes to another site.
		curl_setopt_array($curl, [
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT        => 15,
			CURLOPT_USERAGENT      => 'shiplico-opencart',
			CURLOPT_HTTPHEADER     => [
				'Authorization: Bearer ' . $this->key,
				'Accept: application/ld+json',
				'Accept-Language: ' . $this->language,
				'Content-Type: application/ld+json'
			],
			CURLOPT_HEADERFUNCTION => static function($curl, string $header) use (&$retry_after): int {
				if (stripos($header, 'retry-after:') === 0) {
					$retry_after = (int)substr($header, 12);
				}

				return strlen($header);
			}
		]);

		if ($body !== null) {
			curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
		}

		$response = curl_exec($curl);

		if ($response === false) {
			throw new ApiException(curl_error($curl));
		}

		$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		$answer = json_decode($response, true);
		$answer = is_array($answer) ? $answer : [];

		if ($status < 200 || $status >= 300) {
			throw new ApiException((string)($answer['detail'] ?? $answer['description'] ?? ''), $status, $retry_after);
		}

		return $answer;
	}
}
