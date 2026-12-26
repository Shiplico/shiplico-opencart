# Shiplico for OpenCart

[![CI](https://github.com/Shiplico/shiplico-opencart/actions/workflows/ci.yml/badge.svg)](https://github.com/Shiplico/shiplico-opencart/actions/workflows/ci.yml)

This OpenCart extension sends the paid orders of a shop to [Shiplico](https://github.com/Shiplico) and writes the tracking numbers in them.

The API of OpenCart does not give the list of the orders, so Shiplico cannot read them without this extension.

## Requirements

- OpenCart 4.0.2 or later. OpenCart 3 has another format of extension and does not work.
- The version of PHP that your OpenCart supports. OpenCart 4.0 does not support PHP 8.4.
- A shop in `https://`, to receive the tracking numbers
- The plan Pro, Business or Scale of Shiplico, because the extension uses the API
