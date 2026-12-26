<?php
final class SettingsTest extends ShopTestCase {
	public function testTheKeyConnectsTheShop(): void {
		$this->query("DELETE FROM oc_setting WHERE code = 'shiplico_webhook'");

		$this->assertSame(['success' => 'The shop is connected to Shiplico.'], $this->save());

		[$call] = $this->calls();
		$this->assertSame('POST /webhook-endpoints', $call['call']);
		$this->assertSame('Bearer test-key', $call['key']);
		$this->assertSame('en', $call['language']);
		$this->assertSame(['label.created', 'label.cancelled', 'delivery_modes.updated'], $call['body']['events']);
		$this->assertSame('https://127.0.0.1:18080/index.php?route=extension/shiplico/module/shiplico.webhook', $call['body']['url']);
	}

	public function testTheAddressIsNotCreatedTwice(): void {
		$this->save();

		$this->assertSame(['PUT /webhook-endpoints/webhook-1', 'GET /delivery-modes'], array_column($this->calls(), 'call'));
	}

	public function testADeletedAddressIsCreatedAgain(): void {
		$this->willAnswer(['status' => 404]);
		$this->save();

		$this->assertSame(['PUT /webhook-endpoints/webhook-1', 'POST /webhook-endpoints', 'GET /delivery-modes'], array_column($this->calls(), 'call'));
	}

	public function testAWrongKeyIsNotSaved(): void {
		$this->willAnswer(['status' => 401]);

		$this->assertSame(['error' => ['api-key' => 'The API key is unknown or revoked.']], $this->save(['api_key' => 'wrong-key']));
		$this->assertSame('test-key', $this->query("SELECT value FROM oc_setting WHERE `key` = 'module_shiplico_api_key'")[0]['value']);
	}

	public function testAnEmptyFieldKeepsTheKey(): void {
		$this->save(['api_key' => '', 'notify' => '1']);

		$this->assertSame('Bearer test-key', $this->calls()[0]['key']);
	}

	public function testAStatusIsRequired(): void {
		$this->assertSame(['error' => ['order-status' => 'Choose at least one status.']], $this->save(['order_status' => []]));
	}

	public function testThePageNeverShowsTheKey(): void {
		$page = Shop::admin('extension/shiplico/module/shiplico');

		$this->assertStringContainsString('A key is saved.', $page);
		$this->assertStringContainsString('All the orders reached Shiplico without a problem.', $page);
		$this->assertStringNotContainsString('test-key', $page);
	}

	public function testTheUninstallationLeavesNothing(): void {
		$query = ['extension' => 'shiplico', 'code' => 'shiplico'];

		try {
			Shop::admin('extension/module.uninstall', $query);

			$this->assertSame(['DELETE /webhook-endpoints/webhook-1'], array_column($this->calls(), 'call'));
			$this->assertSame([], $this->query("SHOW TABLES LIKE 'oc_shiplico%'"));
			$this->assertSame([], $this->query("SELECT * FROM oc_setting WHERE code LIKE '%shiplico%'"));
			$this->assertSame([], $this->query("SELECT * FROM oc_event WHERE code = 'shiplico'"));
			$this->assertSame([], $this->query("SELECT * FROM oc_cron WHERE code = 'shiplico'"));
		} finally {
			Shop::admin('extension/module.install', $query);
		}
	}
}
