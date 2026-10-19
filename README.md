# Laravel Business & E-commerce Platform

Laravel 12 and Livewire application covering e-commerce, inventory, sales, reporting, and business workflows.

## Overview

- Product, category, brand, and order modules
- Inventory and business reporting
- Employee and applicant workflows
- PDF generation and spreadsheet exports

## Stack

PHP 8.2+, Laravel 12, Composer, Blade, and Vite.

## Run locally

```bash
git clone https://github.com/AbdulSamadAhsan/Ecommerce.git
cd Ecommerce
composer install
npm install
```

Copy `.env.example` to `.env` and configure a local database, mail, and any external services required by the features you use.

```bash
php artisan key:generate
php artisan migrate
npm run build
php artisan serve
```

Run migrations only against your local development database. For asset development, run `npm run dev` in a second terminal.

## Project structure

- `app/` — application models, controllers, and supporting logic.
- `routes/` — web and API route definitions.
- `database/` — migrations and seeders.
- `resources/` — views and frontend assets.
- `tests/` — automated test sources.

## Checks

Use `php artisan test` for the existing PHP tests and `npm run build` to compile frontend assets. These commands were not run as part of this documentation update.

Queue, broadcasting, Google API, and PDF/export features may require additional services and credentials; inspect the relevant configuration before enabling them.

## Author

[Syed Abdul Samad Ahsan](https://github.com/AbdulSamadAhsan)

## License

The existing project README declares the MIT License. Third-party dependencies and assets retain their respective licenses.
