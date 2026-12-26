# Shiplico for OpenCart

[![CI](https://github.com/Shiplico/shiplico-opencart/actions/workflows/ci.yml/badge.svg)](https://github.com/Shiplico/shiplico-opencart/actions/workflows/ci.yml)

This OpenCart extension sends the paid orders of a shop to [Shiplico](https://github.com/Shiplico) and writes the tracking numbers in them.

The API of OpenCart does not give the list of the orders, so Shiplico cannot read them without this extension.

## Requirements

- OpenCart 4.0.2 or later. OpenCart 3 has another format of extension and does not work.
- The version of PHP that your OpenCart supports. OpenCart 4.0 does not support PHP 8.4.
- A shop in `https://`, to receive the tracking numbers
- The plan Pro, Business or Scale of Shiplico, because the extension uses the API

## Installation

1. In Shiplico, click **Add a shop** and choose the source **CSV file**. This source receives the orders of the extension.
2. Open **API keys** and create a key.
3. Download `shiplico.ocmod.zip` from the [last release](https://github.com/Shiplico/shiplico-opencart/releases). Keep the name of the file, because OpenCart reads it.
4. In OpenCart, open **Extensions > Installer**, upload the archive, then click the install button of its line.
5. Open **Extensions > Extensions**, choose the type **Modules**, then install and edit **Shiplico**.
6. Paste the key, then save.

The extension checks the key. It then asks Shiplico to send the tracking numbers to the shop.

## Settings

| Setting | Default | Effect |
|---|---|---|
| Orders to send | Processing | An order goes to Shiplico when it gets one of these statuses |
| Status after the label | Shipped | The status that the order gets with its tracking number |
| Tell the buyer | No | OpenCart sends the tracking number to the buyer by email |

## How it works

1. An order gets one of the chosen statuses. The extension sends it after the answer to the buyer. With PHP-FPM or LiteSpeed, the checkout never waits for Shiplico.
2. If Shiplico does not answer, the extension tries again five times during about nine hours. These attempts need the scheduled tasks of OpenCart: open **Extensions > Cron Jobs** and call the **CRON URL** every hour. Without them, a late order leaves with the next one.
3. If Shiplico finds a problem, such as a missing phone number, the page of the extension shows it.
4. You correct the order, then click **Send again** on this page.
5. You create the label in Shiplico. The tracking number arrives in the history of the order.

Downloads and the orders that the buyer collects in the shop are not sent. If a product has no weight, the order goes without a weight: the extension never invents a weight. The number of a specimen label never arrives in the shop.

For a parcel that needs a customs declaration, the extension also sends the products and their prices without the taxes. You type the customs code and the country of origin once for each product in Shiplico.

## Pickup points

OpenCart has no standard place for a pickup point. If another extension saves it, add it to the order with the event `system/library/extension/shiplico/order_data/after`:

```php
public function addPickupPoint(string &$route, array &$args, mixed &$output): void {
	$output['pickupPoint'] = $this->findPickupPoint($args[0]);
	$output['pickupNetwork'] = 'mondial_relay';
}
```

`$args[0]` is the number of the order. `pickupPoint` is the complete number, with its letters and leading zeros. `pickupNetwork` is `colissimo`, `mondial_relay`, `gls`, `dpd` or `chronopost`. The event can change every field of the order. The page "API" of the Shiplico documentation lists the fields.

## Uninstallation

1. Open **Extensions > Extensions**, choose the type **Modules**, then uninstall **Shiplico**. The extension deletes its settings, its tables and its address in Shiplico.
2. Open **Extensions > Installer** and uninstall the archive to delete the files.

The tracking numbers stay in the history of the orders.

## Development

The tests run in a real OpenCart. They need a database, which they empty:

```bash
docker run -d --name shiplico-tests -p 3306:3306 -e MARIADB_ROOT_PASSWORD=root mariadb:10.6
composer install
bin/install-shop.sh 4.1.0.4
composer test
```

The tests use the ports 18080 and 18081. The variables `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASSWORD` choose another database.

Build the archive that OpenCart imports:

```bash
make zip
```

### Release

The commits follow [Conventional Commits](https://www.conventionalcommits.org/). To publish a version, merge `main` into `stable`:

```bash
git switch stable
git merge main
git push
```

GitHub runs the tests, then chooses the number from the commits: `fix` changes `0.0.1`, `feat` changes `0.1.0`, and `feat!` changes `1.0.0`. It writes the changelog and creates the release.

## License

This extension is released under the [GNU General Public License, version 3 or later](LICENSE.md).
