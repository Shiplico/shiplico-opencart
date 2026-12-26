<?php
/**
 * Uses the test shop from the outside, as a browser, a buyer or a scheduled task does.
 */
final class Shop {
	private const URL = 'http://127.0.0.1:18080/';

	private static string $token = '';

	public static function logIn(): void {
		preg_match('/login_token=(\w+)/', self::request('admin/index.php?route=common/login')[1], $match);

		$json = json_decode(self::request('admin/index.php?route=common/login.login&login_token=' . $match[1], http_build_query(['username' => 'admin', 'password' => 'test-password', 'redirect' => '']))[1], true);

		preg_match('/user_token=(\w+)/', $json['redirect'], $match);

		self::$token = $match[1];
	}

	/**
	 * Imports the archive of the extension, or only its files when the shop already has the extension.
	 */
	public static function install(): void {
		$root = dirname(__DIR__);

		passthru('make --silent --directory ' . escapeshellarg($root) . ' zip');

		if (is_dir($root . '/.cache/shop/upload/extension/shiplico')) {
			$zip = new ZipArchive();
			$zip->open($root . '/shiplico.ocmod.zip');
			$zip->extractTo($root . '/.cache/shop/upload/extension/shiplico');

			return;
		}

		self::admin('marketplace/installer.upload', [], ['file' => new CURLFile($root . '/shiplico.ocmod.zip')]);

		$install = self::run('query', ['sql' => ["SELECT extension_install_id FROM oc_extension_install WHERE code = 'shiplico'"]])[0];

		self::admin('marketplace/installer.install', $install);
		self::admin('extension/module.install', ['extension' => 'shiplico', 'code' => 'shiplico']);
	}

	/**
	 * Opens a page of the administration.
	 *
	 * @param array<string, string>     $query
	 * @param array<string, mixed>|null $post
	 */
	public static function admin(string $route, array $query = [], ?array $post = null): string {
		$url = 'admin/index.php?' . http_build_query(['route' => $route, 'user_token' => self::$token] + $query);

		return self::request($url, isset($post['file']) || $post === null ? $post : http_build_query($post))[1];
	}

	/**
	 * @param string|array<string, CURLFile>|null $body
	 * @param array<int, string>                  $headers
	 *
	 * @return array{int, string} The status and the body
	 */
	public static function request(string $path, string|array|null $body = null, array $headers = []): array {
		$curl = curl_init(self::URL . $path);

		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 30,
			// OpenCart does not accept a login without it.
			CURLOPT_USERAGENT      => 'shiplico-tests',
			CURLOPT_COOKIEFILE     => __DIR__ . '/../.cache/cookies.txt',
			CURLOPT_COOKIEJAR      => __DIR__ . '/../.cache/cookies.txt',
			CURLOPT_HTTPHEADER     => $headers
		]);

		if ($body !== null) {
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}

		$answer = (string)curl_exec($curl);

		return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer];
	}

	/**
	 * Runs a script of the folder "tests/scripts" in the shop, and gives the value that it returns.
	 *
	 * @param array<string, mixed> $input
	 */
	public static function run(string $script, array $input = []): mixed {
		$env = ['SHIPLICO_TEST' => __DIR__ . '/scripts/' . $script . '.php', 'SHIPLICO_INPUT' => json_encode($input)];

		$process = proc_open([PHP_BINARY, 'test.php'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes, __DIR__ . '/../.cache/shop/upload', $env + getenv());

		$output = stream_get_contents($pipes[1]);

		proc_close($process);

		if (!preg_match('/RESULT (.*)$/m', $output, $match)) {
			throw new RuntimeException($output);
		}

		return json_decode($match[1], true);
	}

	/**
	 * Runs the scheduled tasks of the shop.
	 */
	public static function cron(): void {
		self::request('index.php?route=cron/cron');
	}
}
