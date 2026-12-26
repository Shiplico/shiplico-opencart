<?php
namespace Opencart\Admin\Model\Extension\Shiplico\Module;
/**
 * Can be loaded using $this->load->model('extension/shiplico/module/shiplico');
 */
class Shiplico extends \Opencart\System\Engine\Model {
	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "shiplico_order` (
			`order_id` INT(11) NOT NULL,
			`attempts` TINYINT(4) NOT NULL DEFAULT '0',
			`next_at` DATETIME DEFAULT NULL,
			`problems` TEXT DEFAULT NULL,
			PRIMARY KEY (`order_id`),
			KEY `next_at` (`next_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "shiplico_parcel` (
			`tracking_number` VARCHAR(64) NOT NULL,
			`order_id` INT(11) NOT NULL,
			`carrier` VARCHAR(32) NOT NULL,
			`url` TEXT NOT NULL,
			`cancelled` TINYINT(1) NOT NULL,
			`announced` TINYINT(1) NOT NULL,
			PRIMARY KEY (`tracking_number`),
			KEY `order_id` (`order_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "shiplico_pickup` (
			`order_id` INT(11) NOT NULL,
			`point` VARCHAR(20) NOT NULL,
			`network` VARCHAR(20) NOT NULL,
			`label` TEXT NOT NULL,
			PRIMARY KEY (`order_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "shiplico_delivery_mode` (
			`delivery_mode_id` VARCHAR(36) NOT NULL,
			`position` INT(11) NOT NULL,
			`data` MEDIUMTEXT NOT NULL,
			PRIMARY KEY (`delivery_mode_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
	}

	public function uninstall(): void {
		$this->db->query("DROP TABLE IF EXISTS `" . DB_PREFIX . "shiplico_order`, `" . DB_PREFIX . "shiplico_parcel`, `" . DB_PREFIX . "shiplico_pickup`, `" . DB_PREFIX . "shiplico_delivery_mode`");
	}

	/**
	 * Gives the orders that did not leave: Shiplico found a problem, or did not answer yet.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getOrders(): array {
		$orders = $this->db->query("SELECT * FROM `" . DB_PREFIX . "shiplico_order` WHERE `problems` != '' OR `attempts` > '0' ORDER BY `order_id` DESC LIMIT 100")->rows;

		foreach ($orders as &$order) {
			$order['problems'] = json_decode((string)$order['problems'], true) ?: [];
		}

		return $orders;
	}
}
