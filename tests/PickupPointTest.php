<?php
final class PickupPointTest extends ShopTestCase {
	private const POINTS = ['status' => 200, 'body' => ['totalItems' => 1, 'member' => [[
		'id'         => '066974',
		'network'    => 'mondial_relay',
		'name'       => 'Corner Shop',
		'address'    => '8 Test Street',
		'postalCode' => '78701',
		'city'       => 'Austin',
		'latitude'   => 30.27,
		'longitude'  => -97.74
	]]]];

	private const LABEL = 'Corner Shop, 8 Test Street, 78701 Austin';

	public function testTheBuyerSeesThePointsOfTheDeliveryMode(): void {
		$this->weigh(40, '0.8');
		$order_id = $this->open();
		[$status, $answer] = $this->ask($order_id);

		$this->assertSame([200, 'choice', '78701', null], [$status, $answer['status'], $answer['postalCode'], $answer['chosen']]);
		$this->assertSame('8 Test Street, 78701 Austin', $answer['points'][0]['address']);
		$this->assertSame('GET /pickup-points?deliveryMode=Express+delivery&country=US&postalCode=78701&city=Austin&weight=800', $this->calls()[0]['call']);
	}

	public function testASearchElsewhereForgetsTheCityOfTheOrder(): void {
		[, $answer] = $this->ask($this->open(), query: '&postalCode=10001');

		$this->assertSame('10001', $answer['postalCode']);
		$this->assertStringNotContainsString('city=', $this->calls()[0]['call']);
	}

	public function testAHomeDeliveryShowsNothing(): void {
		$this->assertSame([200, ['status' => 'none']], $this->ask($this->open(), answers: [['status' => 404]]));
	}

	public function testNobodyElseReadsTheOrder(): void {
		$this->open();
		$other = $this->buy([['product_id' => 40, 'quantity' => 1]]);

		$this->assertSame(404, $this->ask($other)[0]);
	}

	public function testTheChoiceGoesToShiplico(): void {
		$order_id = $this->open();

		$this->assertSame([200, ['chosen' => self::LABEL]], $this->ask($order_id, '066974'));
		$body = $this->calls()[1]['body'];
		$this->assertSame(['066974', 'mondial_relay'], [$body['pickupPoint'], $body['pickupNetwork']]);
		$this->assertSame(self::LABEL, $this->ask($order_id)[1]['chosen']);
	}

	public function testAnUnpaidOrderKeepsTheChoiceForLater(): void {
		$order_id = $this->open(1);
		$this->ask($order_id, '066974');

		$this->assertCount(1, $this->calls());
		$this->assertSame(self::LABEL, $this->ask($order_id)[1]['chosen']);
	}

	/**
	 * @dataProvider provideRefusals
	 */
	public function testARefusedChoiceIsNotSaved(string $point, array $answers, int $status): void {
		$order_id = $this->open();

		$this->assertSame($status, $this->ask($order_id, $point, $answers)[0]);
		$this->assertSame([], $this->query('SELECT * FROM oc_shiplico_pickup'));
	}

	public static function provideRefusals(): iterable {
		yield 'unknown point' => ['000001', [self::POINTS], 422];
		yield 'label already created' => ['066974', [self::POINTS, ['status' => 409]], 409];
		yield 'no answer' => ['066974', [['status' => 503]], 503];
	}

	public function testTheChoiceStaysWhenShiplicoDoesNotAnswer(): void {
		$order_id = $this->open();
		$this->ask($order_id, '066974', [self::POINTS, ['status' => 503]]);

		$this->assertSame('1', (string)$this->query('SELECT attempts FROM oc_shiplico_order')[0]['attempts']);
		$this->assertSame(self::LABEL, $this->ask($order_id)[1]['chosen']);
	}

	public function testThePageThatThanksTheBuyerHasTheMap(): void {
		$order_id = $this->open();
		$page = Shop::request('index.php?route=checkout/success')[1];

		$this->assertMatchesRegularExpression('/data-shiplico-pickup-point="[^"]*shiplico\.points[^"]*order_id=' . $order_id . '"/', $page);
		$this->assertStringContainsString('Your pickup point', $page);

		preg_match_all('#extension/shiplico/catalog/view/[\w/.-]+#', $page, $files);
		$this->assertCount(4, $files[0]);

		foreach ($files[0] as $file) {
			$this->assertSame(200, Shop::request($file)[0], $file);
		}
	}

	/**
	 * Buys a product, then opens the page that thanks the buyer.
	 */
	private function open(int $status = 2): int {
		$order_id = $this->buy([['product_id' => 40, 'quantity' => 1]], status: $status);

		Shop::request('index.php?route=common/home');
		// The administration has its own session, with another path.
		preg_match('#\t/\t.*OCSESSID\t(\S+)#', file_get_contents(__DIR__ . '/../.cache/cookies.txt'), $match);
		$data = Shop::run('session', ['id' => $match[1], 'order_id' => $order_id]);
		$this->assertSame($order_id, $data['order_id']);

		Shop::request('index.php?route=checkout/success');
		$this->calls();

		return $order_id;
	}

	/**
	 * Asks the points, or chooses one.
	 *
	 * @param array<int, array<string, mixed>> $answers
	 *
	 * @return array{int, mixed}
	 */
	private function ask(int $order_id, ?string $point = null, array $answers = [self::POINTS], string $query = ''): array {
		$this->willAnswer(...$answers);

		[$status, $body] = Shop::request('index.php?route=extension/shiplico/module/shiplico.points&order_id=' . $order_id . $query, $point === null ? null : json_encode(['point' => $point]), ['Content-Type: application/json']);

		return [$status, json_decode($body, true)];
	}
}
