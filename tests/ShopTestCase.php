<?php
use PHPUnit\Framework\TestCase;

/**
 * Starts each test with a connected shop, without any order.
 */
abstract class ShopTestCase extends TestCase {
	protected const SETTINGS = ['api_key' => 'test-key', 'order_status' => ['2'], 'shipped_status_id' => '3', 'notify' => '0'];

	private const CACHE = __DIR__ . '/../.cache/';

	protected function setUp(): void {
		$this->query(...array_map(static fn($table) => 'TRUNCATE oc_' . $table, ['order', 'order_product', 'order_option', 'order_history', 'shiplico_order', 'shiplico_parcel', 'shiplico_pickup', 'shiplico_delivery_mode']));

		$this->willAnswer();
		$this->save();
		$this->calls();
	}

	protected function tearDown(): void {
		$this->assertStringNotContainsString('extension/shiplico', file_get_contents(self::CACHE . 'shop/upload/system/storage/logs/error.log'));
	}

	/**
	 * Saves the settings of the extension.
	 *
	 * @param array<string, mixed> $settings
	 *
	 * @return array<string, mixed>
	 */
	protected function save(array $settings = []): array {
		return json_decode(Shop::admin('extension/shiplico/module/shiplico.save', [], $settings + self::SETTINGS), true);
	}

	/**
	 * Prepares the next answers of Shiplico.
	 *
	 * @param array{status: int, body?: array<string, mixed>, headers?: array<int, string>} ...$answers
	 */
	protected function willAnswer(array ...$answers): void {
		file_put_contents(self::CACHE . 'answers.json', json_encode($answers));
	}

	/**
	 * Gives the calls that Shiplico received since the last time.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function calls(): array {
		$calls = array_map(static fn($line) => json_decode($line, true), @file(self::CACHE . 'calls.jsonl') ?: []);

		@unlink(self::CACHE . 'calls.jsonl');

		return $calls;
	}

	/**
	 * @param array<int, array<string, mixed>> $products
	 * @param array<string, string>|null       $method
	 */
	protected function buy(array $products, ?array $method = ['name' => 'Express delivery', 'code' => 'flat.flat'], int $status = 2): int {
		return Shop::run('order', ['products' => $products, 'method' => $method, 'status' => $status]);
	}

	/**
	 * Changes the weight of a product of the demonstration. The classes are: 1 kg, 2 g, 5 lb and 6 oz.
	 */
	protected function weigh(int $product_id, string $weight, int $class = 1, bool $shipping = true): void {
		$this->query("UPDATE oc_product SET weight = '$weight', weight_class_id = $class, shipping = " . (int)$shipping . " WHERE product_id = $product_id");
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	protected function query(string ...$sql): array {
		return Shop::run('query', ['sql' => $sql]);
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	protected function history(int $order_id): array {
		return $this->query("SELECT order_status_id, comment, notify FROM oc_order_history WHERE order_id = $order_id AND comment != '' ORDER BY order_history_id");
	}
}
