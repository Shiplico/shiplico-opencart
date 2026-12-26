<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Shiplico did not accept a call. The code is the HTTP status, or 0 when Shiplico did not answer.
 */
class ApiException extends \Exception {
	/**
	 * @param string $message     The explanation, or an empty text
	 * @param int    $status      The HTTP status, or 0
	 * @param int    $retry_after The number of seconds to wait, given by Shiplico
	 */
	public function __construct(string $message, int $status = 0, private int $retry_after = 0) {
		parent::__construct($message, $status);
	}

	public function getRetryAfter(): int {
		return $this->retry_after;
	}

	/**
	 * Tells whether the same call can succeed later.
	 */
	public function isTemporary(): bool {
		return $this->code == 0 || $this->code == 429 || $this->code >= 500;
	}
}
