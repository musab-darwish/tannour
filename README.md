<div align="center">

<img src="public/favicon.svg" alt="" width="72">

# تنّور · Tannour

**The whole day of a neighbourhood bakery, from the sack of flour to the last kilo on the shelf.**

[![CI](https://github.com/musab-darwish/tannour/actions/workflows/ci.yml/badge.svg)](https://github.com/musab-darwish/tannour/actions/workflows/ci.yml)

[Case study](docs/CASE-STUDY.md) · [Run it](#run-it) · [بالعربية](#بالعربية)

</div>

![The selling screen: four weight buttons, the price and one button to save](docs/screenshots/sell.png)

Baladi bakeries in Gaza sell bread by the kilo, bake flour that customers bring from home, and supply shelters, schools and community kitchens that pay later. Tannour runs all of it in one place. The interface is in Arabic, right to left, and works on a phone.

## What it does

- **Selling:** a sale in two taps, by weight. Cash or transfer, thermal receipts, and shifts that close with a cash count.
- **Institutions:** orders for a given day, delivery by actual weight, invoices due later, payments ahead, and account statements.
- **Customers' flour:** it is weighed and checked, baked for a fee, and given back as a bread balance to draw from.
- **Production:** every batch is recorded by the baker and confirmed by someone else.
- **The nightly bread count:** what was baked, sold, delivered and thrown away, against what is really on the shelf.
- **Stock and purchases:** materials, suppliers and their accounts, and stock counts with approval.
- **People:** a role for each job, and a log of changes that nobody can edit.

| | |
| --- | --- |
| ![Orders from institutions for tomorrow](docs/screenshots/orders.png) **Tomorrow's orders** | ![The bread count: expected against found](docs/screenshots/bread-count.png) **The nightly bread count** |
| ![An institution's account statement](docs/screenshots/statement.png) **An institution's account** | ![The day's baking, batch by batch](docs/screenshots/production.png) **The day's baking** |

<p align="center">
  <img src="docs/screenshots/sell-phone.png" alt="Selling on a phone" width="30%">
  <img src="docs/screenshots/home-phone.png" alt="The owner's home page on a phone" width="30%">
  <img src="docs/screenshots/invoice.png" alt="A printed invoice for an institution" width="30%">
</p>

## How it is built

Laravel 13, Livewire 4, Tailwind 4 and MySQL 8.4, on PHP 8.5. It uses no outside service or CDN while running.

- **Money and weights are exact:** `decimal` columns and BCMath, never floats.
- **The database guards the books too:** triggers refuse to change prices or the activity log after they are saved, and nothing financial is deleted, only cancelled with a reason.
- **Two people at once, or one double tap, cannot spend the same balance or sell twice:** row locks and one-time request tokens.
- **More than 900 tests** run on real MySQL. Every push is also checked by Larastan and Pint, and for known vulnerabilities.

The reasons behind these choices are in the [case study](docs/CASE-STUDY.md).

## Run it

You need PHP 8.5, Composer, Node 22 or newer, and MySQL 8.4.

1. Create the database and its user in MySQL, as an administrator:

   ```sql
   CREATE DATABASE tannour_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'tannour'@'localhost' IDENTIFIED BY 'choose-a-password';
   GRANT ALL ON tannour_demo.* TO 'tannour'@'localhost';
   SET PERSIST log_bin_trust_function_creators = 1;
   ```

2. Install, and build the interface:

   ```bash
   git clone https://github.com/musab-darwish/tannour.git
   cd tannour
   composer install
   npm ci
   npm run build
   cp .env.example .env
   php artisan key:generate
   ```

3. In `.env`, set `DB_DATABASE=tannour_demo`, your `DB_PASSWORD`, and `DEMO_MODE=true`.

4. Fill it with a week of a made-up bakery's life, and its workers' pay over the weeks before, and open <http://localhost:8000>:

   ```bash
   php artisan demo:reset
   php artisan serve
   ```

Choose who you are in the bakery and walk in; there is no password. The brand font is not in the repository because [its license](resources/fonts/thmanyah-sans/README.md) does not allow it, so you will see your system's font instead.

## Status

Eight of nine planned phases are done. Still to come: reports, the owner's dashboard, and alerts. It has not been used in a real bakery yet.

## License

All rights reserved. You may read the code and run it on your own machine to evaluate it; see [LICENSE](LICENSE).

---

<div dir="rtl">

## بالعربية

**تنّور** نظام لإدارة مخبز بلدي يبيع الخبز بالكيلو: البيع، وطلبات المؤسسات، وخَبز طحين الزبائن، والإنتاج، والمخزون، ومطابقة الخبز كل ليلة.

اخترت هذه الفكرة لأن المخابز البلدية انتشرت عندنا في غزة بسبب الحرب، وصار الناس يعتمدون عليها. المشروع للتعلّم ولمعرض أعمالي، ولم يُستخدم في مخبز حقيقي بعد.

الكود متاح للقراءة والتجربة على جهازك، وكل الحقوق محفوظة.

**مصعب درويش** · [github.com/musab-darwish](https://github.com/musab-darwish)

</div>
