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

- **Selling:** a sale in two taps, by weight. Cash or transfer, thermal receipts, and shifts that close with a cash count. Sales written on paper while the internet was down are entered afterwards at the time they were made (the demo has one such morning).
- **Institutions:** orders for a given day (the next one like the last in one tap), delivery by actual weight with a line on the printed invoice for whoever takes the bread to sign, invoices due later, payments ahead, a debt limit for each, account statements, and a printed receipt for each payment once its money has arrived.
- **Customers' flour:** it is weighed and checked, baked for a fee, and given back as a bread balance to draw from.
- **Initiatives:** flour, fuel or money from a sponsor, with balances of their own. The bread is handed out free with proof of delivery, or sold for less, and the sponsor gets a report.
- **Production:** every batch is recorded by the baker and confirmed by someone else.
- **The nightly bread count:** what was baked, sold, delivered and thrown away, against what is really on the shelf.
- **Stock and purchases:** materials, suppliers and their accounts, and stock counts with approval.
- **Workers and pay:** attendance, advances paid back in instalments, bonuses and deductions, and payrolls that cannot change once approved, with payslips.
- **Expenses:** rent, electricity, gas and the rest, paid from the drawer or from outside it.
- **Reports:** sales (the shop's apart from the institutions'), production and waste, shifts, debts, stock, workers, and what a kilo of bread really costs, for any run of working days. Each one prints.
- **The owner's home page:** today's figures (the shop's sales kept apart from the bread institutions take now and pay for later), the shop's sales over the last 30 days, the cost of a kilo against its price month by month, and alerts for whatever needs someone.
- **People:** a role for each job, and a log of changes that nobody can edit.

![The shop's sales over the last 30 days, and the cost of a kilo against its selling price](docs/screenshots/charts.png)

| | |
| --- | --- |
| ![The owner's home page: alerts and today's figures](docs/screenshots/home.png) **The owner's home page** | ![The day's baking, batch by batch](docs/screenshots/production.png) **The day's baking** |
| ![Orders from institutions for tomorrow](docs/screenshots/orders.png) **Tomorrow's orders** | ![The bread count: expected against found](docs/screenshots/bread-count.png) **The nightly bread count** |
| ![An institution's account statement](docs/screenshots/statement.png) **An institution's account** | ![The cost of a kilo, worked out step by step](docs/screenshots/cost.png) **What a kilo costs** |
| ![A weekly payroll, approved and paid](docs/screenshots/payroll.png) **A week's payroll** | ![An initiative's flour, bread and money](docs/screenshots/initiative.png) **A sponsor's initiative** |

<p align="center">
  <img src="docs/screenshots/sell-phone.png" alt="Selling on a phone" width="30%">
  <img src="docs/screenshots/home-phone.png" alt="The owner's home page on a phone" width="30%">
  <img src="docs/screenshots/invoice.png" alt="A printed invoice for an institution" width="30%">
</p>

## How it is built

Laravel 13, Livewire 4, Tailwind 4 and MySQL 8.4, on PHP 8.5. It uses no outside service or CDN while running, and the charts are drawn on the server without a chart library.

- **Money and weights are exact:** `decimal` columns and BCMath, never floats.
- **The database guards the books too:** triggers refuse to change prices or the activity log after they are saved, and nothing financial is deleted, only cancelled with a reason.
- **Two people at once, or one double tap, cannot spend the same balance or sell twice:** row locks and one-time request tokens.
- **More than 1,200 tests** run on real MySQL, and fail on any N+1 query or silently dropped field. Every push is also checked by Larastan and Pint, and for known vulnerabilities.

The reasons behind these choices are in the [case study](docs/CASE-STUDY.md).

## Run it

You need PHP 8.5 with the `bcmath`, `pdo_mysql` and `zip` extensions, Composer, Node 22 or newer, and MySQL 8.4.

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

4. Fill it with two months of a made-up bakery's life (it takes about a minute), and open <http://localhost:8000>:

   ```bash
   php artisan demo:reset
   php artisan serve
   ```

Choose who you are in the bakery and walk in; there is no password. The brand font is not in the repository because [its license](resources/fonts/thmanyah-sans/README.md) does not allow it, so you will see your system's font instead.

The screenshots on this page are retaken with `npm run screenshots`, in the daytime (so a cashier has a shift open), with the brand font installed and `DEMO_MODE` off; the steps are at the top of [the script](scripts/screenshots.mjs).

## Status

All nine planned phases are done. It has not been used in a real bakery yet.

## License

All rights reserved. You may read the code and run it on your own machine to evaluate it; see [LICENSE](LICENSE).

---

<div dir="rtl">

## بالعربية

**تنّور** نظام لإدارة مخبز بلدي يبيع الخبز بالكيلو: البيع، وطلبات المؤسسات، وخَبز طحين الزبائن، ومبادرات الجهات الداعمة، والإنتاج، والمخزون، ومطابقة الخبز كل ليلة، والعمال ورواتبهم، والمصاريف، والتقارير، وصفحة لصاحب المخبز فيها أرقام اليوم وتكلفة الكيلو والتنبيهات.

اخترت هذه الفكرة لأن المخابز البلدية انتشرت عندنا في غزة بسبب الحرب، وصار الناس يعتمدون عليها. المشروع للتعلّم ولمعرض أعمالي، ولم يُستخدم في مخبز حقيقي بعد.

الكود متاح للقراءة والتجربة على جهازك، وكل الحقوق محفوظة.

**مصعب درويش** · [github.com/musab-darwish](https://github.com/musab-darwish)

</div>
