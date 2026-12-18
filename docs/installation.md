# Installation

## Requirements

|               |                                                                                                                                                       |
| ------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP           | `^8.4`                                                                                                                                                |
| dry-ecommerce | `^3.41` — the payment ledger (3.12.0), `TestModeInterface` (3.35.0), `SupplementsPaymentInterface` (3.40.0) and `ResolvesPaymentIdInterface` (3.41.0) |
| oak           | `^3.0 \|\| ^4.0`                                                                                                                                      |

dry `^4` arrives transitively through dry-ecommerce. Note the
version numbering: dry-ecommerce's modern line (php 8.4, dry 4) is tagged
`3.x` by its auto-release — `3.41` is a floor, not the old 3.x codebase.

## Getting the package

```sh
composer require tallieutallieu/dry-mollie
```

None of the three packages is on Packagist, so the project needs their VCS
repositories — dry-mollie from GitHub over SSH, dry-ecommerce over plain git
(`no-api` avoids GitHub's authenticated API), dry from Bitbucket over SSH:

```json
"repositories": [
  { "type": "vcs", "url": "git@github.com:TallieuTallieu/dry-mollie.git" },
  {
    "type": "vcs",
    "url": "https://github.com/TallieuTallieu/dry-ecommerce",
    "no-api": true
  },
  { "type": "vcs", "url": "git@bitbucket.org:tallieu/dry3.git" }
]
```

## Registering the service provider

```php
$app->register([
    // ...
    \Tnt\Ecommerce\EcommerceServiceProvider::class,
    \Tnt\Mollie\MollieServiceProvider::class,
]);
```

And point dry-ecommerce at the gateway:

```php
// config/ecommerce.php
'payment' => \Tnt\Mollie\MolliePayment::class,
```

## Development

```sh
make docker    # dry-mollie-dev container (php8.4 dry-docker image)
make test      # Pest
make phpstan   # PHPStan level 9, no baseline
make yarn-format
```
