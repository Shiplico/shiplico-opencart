<?php
final class OrderTest extends ShopTestCase {
	public function testAPaidOrderGoesToShiplico(): void {
		$this->weigh(40, '0.8');
		$this->weigh(28, '500', 2);

		$order_id = $this->buy([['product_id' => 40, 'quantity' => 2], ['product_id' => 28, 'quantity' => 1]]);

		[$call] = $this->calls();
		$this->assertSame('PUT /orders/' . $order_id, $call['call']);
		$this->assertSame('Bearer test-key', $call['key']);
		$this->assertEqualsWithDelta(time(), strtotime($call['body']['placedAt']), 60);
		$this->assertSame([2, 1], array_column($call['body']['articles'], 'quantity'));
		$this->assertSame(['Product', 'Product'], array_column($call['body']['articles'], 'name'));
		$this->assertGreaterThan(0, $call['body']['articles'][0]['unitPrice']);
		$this->assertSame('USD', $call['body']['currency']);
		unset($call['body']['placedAt'], $call['body']['articles'], $call['body']['currency'], $call['body']['shippingPrice']);
		$this->assertSame([
			'reference'    => (string)$order_id,
			'deliveryMode' => 'Express delivery',
			'recipient'    => [
				'name'       => "Alix O'Example",
				'line1'      => '1 Test Street',
				'postalCode' => '78701',
				'city'       => 'Austin',
				'state'      => 'TX',
				'country'    => 'US',
				'phone'      => '+15125550100',
				'email'      => 'buyer@example.com'
			],
			'weight'       => '2.1',
			'weightUnit'   => 'kg'
		], $call['body']);
	}

	public function testAnOrderWithoutPaymentStays(): void {
		$this->buy([['product_id' => 40, 'quantity' => 1]], status: 1);

		$this->assertSame([], $this->calls());
	}

	/**
	 * @dataProvider provideOrdersWithoutParcel
	 */
	public function testAnOrderWithoutParcelStays(?array $method): void {
		$this->buy([['product_id' => 40, 'quantity' => 1]], $method);

		$this->assertSame([], $this->calls());
		$this->assertSame([], $this->query('SELECT * FROM oc_shiplico_order'));
	}

	public static function provideOrdersWithoutParcel(): iterable {
		yield 'downloads' => [null];
		yield 'pickup in the shop' => [['name' => 'Pickup', 'code' => 'pickup.pickup']];
	}

	public function testOneUnknownWeightMakesTheTotalUnknown(): void {
		$this->weigh(40, '0.8');
		$this->weigh(28, '0');

		$this->buy([['product_id' => 40, 'quantity' => 1], ['product_id' => 28, 'quantity' => 1]]);

		$this->assertArrayNotHasKey('weight', $this->calls()[0]['body']);
	}

	public function testADownloadHasNoWeight(): void {
		$this->weigh(40, '0.8');
		$this->weigh(28, '0', 1, false);

		$this->buy([['product_id' => 40, 'quantity' => 1], ['product_id' => 28, 'quantity' => 1]]);

		$this->assertSame('0.8', $this->calls()[0]['body']['weight']);
	}

	public function testAnOptionChangesTheWeight(): void {
		$this->weigh(42, '1');
		[$option] = $this->query('SELECT * FROM oc_product_option_value WHERE product_id = 42 LIMIT 1');
		$this->query("UPDATE oc_product_option_value SET weight = '0.25', weight_prefix = '+' WHERE product_option_value_id = " . $option['product_option_value_id']);

		$this->buy([['product_id' => 42, 'quantity' => 2, 'option' => [['product_option_id' => $option['product_option_id'], 'product_option_value_id' => $option['product_option_value_id'], 'name' => 'Size', 'value' => 'Large', 'type' => 'radio']]]]);

		$this->assertSame('2.5', $this->calls()[0]['body']['weight']);
	}

	public function testAProblemIsShownUntilItIsCorrected(): void {
		$problem = ['code' => 'phone_missing', 'field' => 'Phone', 'action' => 'Ask the buyer for <the> number.', 'blocking' => true];
		$this->willAnswer(['status' => 200, 'body' => ['problems' => [$problem, ['blocking' => false] + $problem]]]);
		$order_id = $this->buy([['product_id' => 40, 'quantity' => 1]]);

		$page = Shop::admin('extension/shiplico/module/shiplico');
		$this->assertSame(1, substr_count($page, 'Phone: Ask the buyer for &lt;the&gt; number.'));
		$this->assertStringContainsString('order_id=' . $order_id, $page);

		$this->calls();
		$this->assertSame(['success' => 'The orders were sent again.'], json_decode(Shop::admin('extension/shiplico/module/shiplico.retry', [], []), true));
		$this->assertSame(['PUT /orders/' . $order_id], array_column($this->calls(), 'call'));
		$this->assertStringContainsString('All the orders reached Shiplico without a problem.', Shop::admin('extension/shiplico/module/shiplico.list'));
	}

	public function testTheShopTriesAgainWhenShiplicoDoesNotAnswer(): void {
		$this->willAnswer(['status' => 503], ['status' => 429, 'headers' => ['Retry-After: 900']]);
		$order_id = $this->buy([['product_id' => 40, 'quantity' => 1]]);

		$this->assertSame(['attempts' => '1', 'seconds' => '60'], $this->wait());
		$this->assertStringContainsString('Shiplico did not answer. The shop tries again later.', Shop::admin('extension/shiplico/module/shiplico'));

		$this->comeBackLater();
		$this->assertSame(['attempts' => '2', 'seconds' => '900'], $this->wait());

		$this->comeBackLater();
		$this->assertSame(['PUT /orders/' . $order_id], array_unique(array_column($this->calls(), 'call')));
		$this->assertSame([['attempts' => '0', 'next_at' => null, 'problems' => '']], $this->query('SELECT attempts, next_at, problems FROM oc_shiplico_order'));
	}

	public function testTheShopStopsAfterSixAttempts(): void {
		$this->willAnswer(...array_fill(0, 7, ['status' => 503]));
		$this->buy([['product_id' => 40, 'quantity' => 1]]);
		for ($i = 0; $i < 6; $i++) {
			$this->comeBackLater();
		}

		$this->assertCount(6, $this->calls());
		$this->assertStringContainsString('Shiplico answered with the status 503.', Shop::admin('extension/shiplico/module/shiplico'));
	}

	public function testARefusedOrderIsNotSentAgain(): void {
		$this->willAnswer(['status' => 422, 'body' => ['detail' => 'recipient.country: This value is not a valid country.']]);
		$this->buy([['product_id' => 40, 'quantity' => 1]]);
		$this->comeBackLater();

		$this->assertCount(1, $this->calls());
		$this->assertStringContainsString('recipient.country: This value is not a valid country.', Shop::admin('extension/shiplico/module/shiplico'));
	}

	public function testAnOrderWithALabelIsNotAnError(): void {
		$this->willAnswer(['status' => 409, 'body' => ['detail' => 'The order is in a batch.']]);
		$this->buy([['product_id' => 40, 'quantity' => 1]]);

		$this->assertStringContainsString('All the orders reached Shiplico without a problem.', Shop::admin('extension/shiplico/module/shiplico'));
	}

	/**
	 * @return array{attempts: string, seconds: string}
	 */
	private function wait(): array {
		[$row] = $this->query('SELECT attempts, TIMESTAMPDIFF(SECOND, NOW(), next_at) AS seconds FROM oc_shiplico_order');

		return ['attempts' => $row['attempts'], 'seconds' => (string)(int)(ceil($row['seconds'] / 30) * 30)];
	}

	private function comeBackLater(): void {
		$this->query('UPDATE oc_shiplico_order SET next_at = NOW() WHERE next_at IS NOT NULL', "UPDATE oc_cron SET date_modified = '2020-01-01' WHERE action LIKE '%shiplico.cron'");

		Shop::cron();
	}
}
