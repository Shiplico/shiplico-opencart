<?php
final class DeliveryModeTest extends ShopTestCase {
	private const ID = '01a2b37d-e983-759f-9665-cf30719afbec';

	private const AUSTIN = ['country_id' => 223, 'zone_id' => 3669, 'postcode' => '78701'];

	private const MODE = [
		'id'          => self::ID,
		'name'        => 'Tracked & insured',
		'description' => '2 working days',
		'carrier'     => 'ups',
		'carrierName' => 'UPS',
		'service'     => 'ups_standard',
		'currency'    => 'USD',
		'prices'      => [
			['country' => 'US', 'maxWeight' => 5000, 'amount' => 1490],
			['country' => 'US', 'maxWeight' => 1000, 'amount' => 990],
			['country' => 'RE', 'maxWeight' => 1000, 'amount' => 2990]
		]
	];

	protected function setUp(): void {
		parent::setUp();

		$this->weigh(40, '0.4');
	}

	public function testTheCheckoutShowsThePriceOfTheCart(): void {
		$this->offer(self::MODE);

		$this->assertSame([self::ID => [
			'code'          => 'shiplico.' . self::ID,
			'name'          => 'Tracked &amp; insured (2 working days)',
			'shiplico_mode' => 'Tracked &amp; insured',
			'cost'          => 9.9,
			'tax_class_id'  => 0,
			'text'          => '$9.90'
		]], $this->quote(2)['quote']);
		$this->assertSame([], $this->calls());
		$this->assertSame('$14.90', $this->quote(3)['quote'][self::ID]['text']);
	}

	public function testTheDeliveryIsFreeFromAnAmount(): void {
		$this->offer(['freeFrom' => 20000] + self::MODE);

		$this->assertSame('$9.90', $this->quote(1)['quote'][self::ID]['text']);
		$this->assertSame('$0.00', $this->quote(2)['quote'][self::ID]['text']);
	}

	public function testAnOverseasTerritoryHasItsOwnPrice(): void {
		$this->offer(self::MODE);

		$this->assertSame('$29.90', $this->quote(1, ['country_id' => 74, 'zone_id' => 0, 'postcode' => '97400'])['quote'][self::ID]['text']);
	}

	/**
	 * @dataProvider provideCartsWithoutMode
	 */
	public function testAModeThatDoesNotFitIsNotShown(array $changes, int $quantity, array $address): void {
		$this->offer($changes + self::MODE);

		$this->assertNull($this->quote($quantity, $address));
	}

	public static function provideCartsWithoutMode(): iterable {
		yield 'another country' => [[], 1, ['country_id' => 74, 'zone_id' => 0, 'postcode' => '75001']];
		yield 'heavy cart' => [[], 13, self::AUSTIN];
		yield 'another currency' => [['currency' => 'EUR'], 1, self::AUSTIN];
	}

	public function testTheOldModesStayWhenShiplicoDoesNotAnswer(): void {
		$this->offer(self::MODE);
		$this->willAnswer(['status' => 503]);
		$this->query("UPDATE oc_cron SET date_modified = '2020-01-01' WHERE action LIKE '%cronModes'");
		Shop::cron();

		$this->assertSame(['GET /delivery-modes'], array_column($this->calls(), 'call'));
		$this->assertNotNull($this->quote(1));
	}

	public function testAMessageOfShiplicoChangesTheModes(): void {
		$this->offer(self::MODE);
		$this->willAnswer(['status' => 200, 'body' => ['member' => []]]);

		$body = json_encode(['type' => 'delivery_modes.updated', 'timestamp' => date(DATE_ATOM), 'data' => []]);
		$time = time();
		$signature = base64_encode(hash_hmac('sha256', "msg_1.$time.$body", 'test-secret', true));
		[$status] = Shop::request('index.php?route=extension/shiplico/module/shiplico.webhook', $body, ['Content-Type: application/json', 'Webhook-Id: msg_1', 'Webhook-Timestamp: ' . $time, 'Webhook-Signature: v1,' . $signature]);

		$this->assertSame(204, $status);
		$this->assertNull($this->quote(1));
	}

	public function testTheOrderGivesTheNameOfTheMode(): void {
		$this->offer(self::MODE);
		$this->buy([['product_id' => 40, 'quantity' => 1]], $this->quote(1)['quote'][self::ID]);

		$this->assertSame('Tracked & insured', $this->calls()[0]['body']['deliveryMode']);
	}

	/**
	 * Saves the settings, which reads the modes.
	 */
	private function offer(array ...$modes): void {
		$this->willAnswer(['status' => 200, 'body' => ['id' => 'webhook-1']], ['status' => 200, 'body' => ['member' => $modes]]);
		$this->save();
		$this->calls();
	}

	private function quote(int $quantity, array $address = self::AUSTIN): ?array {
		return Shop::run('quote', ['products' => [['product_id' => 40, 'quantity' => $quantity]], 'address' => $address]);
	}
}
