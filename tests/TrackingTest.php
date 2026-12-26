<?php
final class TrackingTest extends ShopTestCase {
	private int $order_id;

	protected function setUp(): void {
		parent::setUp();

		$this->order_id = $this->buy([['product_id' => 40, 'quantity' => 1]]);
		$this->calls();
	}

	public function testTheTrackingNumberArrivesInTheOrder(): void {
		$this->assertSame(204, $this->receive('label.created'));

		$this->assertSame([['order_status_id' => '3', 'comment' => 'Your parcel leaves with UPS. Tracking number: 1Z999. https://tracking.example.com/1Z999?a=1&amp;b=2', 'notify' => '0']], $this->history($this->order_id));
		$this->assertSame([], $this->calls(), 'The new status does not send the order again.');
	}

	public function testTheMerchantKeepsTheStatusAndTellsTheBuyer(): void {
		$this->save(['shipped_status_id' => '0', 'notify' => '1']);
		$this->calls();
		$this->receive('label.created');

		$this->assertSame(['order_status_id' => '2', 'notify' => '1'], array_diff_key($this->history($this->order_id)[0], ['comment' => '']));
		$this->assertSame([], $this->calls());
	}

	public function testTheSameMessageTwiceWritesOneNumber(): void {
		$this->receive('label.created');
		$this->receive('label.created');

		$this->assertCount(1, $this->history($this->order_id));
	}

	public function testTwoParcelsWriteTwoNumbers(): void {
		$this->receive('label.created');
		$this->receive('label.created', ['trackingNumber' => '1Z000']);

		$this->assertCount(2, $this->history($this->order_id));
	}

	public function testACancelledLabelIsWrittenOnce(): void {
		$this->receive('label.created');
		$this->receive('label.cancelled');
		$this->receive('label.cancelled');

		$history = $this->history($this->order_id);
		$this->assertCount(2, $history);
		$this->assertSame('The label with the tracking number 1Z999 was cancelled in Shiplico.', $history[1]['comment']);
	}

	/**
	 * @dataProvider provideIgnoredParcels
	 */
	public function testTheOtherParcelsAreIgnored(array $parcel): void {
		$this->assertSame(204, $this->receive('label.created', $parcel));

		$this->assertSame([], $this->history($this->order_id));
	}

	public static function provideIgnoredParcels(): iterable {
		yield 'specimen' => [['simulated' => true]];
		yield 'return' => [['isReturn' => true]];
		yield 'order of another shop' => [['order' => ['id' => '1', 'reference' => 'CMD-1']]];
		yield 'unknown order' => [['order' => ['id' => '999', 'reference' => '999']]];
	}

	/**
	 * @dataProvider provideWrongSignatures
	 */
	public function testAWrongSignatureIsRefused(string $secret, int $age): void {
		$this->assertSame(401, $this->receive('label.created', [], $secret, $age));

		$this->assertSame([], $this->history($this->order_id));
	}

	public static function provideWrongSignatures(): iterable {
		yield 'other secret' => ['other-secret', 0];
		yield 'old message' => ['test-secret', 600];
	}

	/**
	 * @param array<string, mixed> $parcel
	 */
	private function receive(string $event, array $parcel = [], string $secret = 'test-secret', int $age = 0): int {
		$body = json_encode(['type' => $event, 'data' => $parcel + [
			'order'          => ['id' => (string)$this->order_id, 'reference' => (string)$this->order_id],
			'carrier'        => 'ups',
			'carrierName'    => 'UPS',
			'trackingNumber' => '1Z999',
			'trackingUrl'    => 'https://tracking.example.com/1Z999?a=1&b=2',
			'simulated'      => false,
			'isReturn'       => false
		]]);

		$time = time() - $age;
		$signature = base64_encode(hash_hmac('sha256', "message-1.$time.$body", $secret, true));

		return Shop::request('index.php?route=extension/shiplico/module/shiplico.webhook', $body, ['Content-Type: application/json', 'webhook-id: message-1', 'webhook-timestamp: ' . $time, 'webhook-signature: v1,' . $signature])[0];
	}
}
