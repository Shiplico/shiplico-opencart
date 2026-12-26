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
