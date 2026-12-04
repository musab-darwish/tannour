# Case study: Tannour

A management system for a baladi bakery in Gaza. It is a learning and portfolio project by Musab Darwish, and it has not been used in a real bakery yet. The bakery in the screenshots is made up.

## Why a bakery

Because of the war, baladi bakeries have spread across Gaza, and people depend on them. I wanted to build something that answers a need in my own community, and this one is close to everybody.

It also turned out to be a harder problem than a shop with a price list:

- Bread is sold **by weight**, so every sale is a measurement.
- Some customers bring **their own flour** and take bread for it over several days.
- Shelters, schools and community kitchens order large amounts and **pay later**, or ahead.
- The working day starts **before dawn**, not at midnight.
- Many payments are **bank transfers**, which somebody has to find in the bank's app.

## Five problems and what the system does about them

### 1. Did all the bread go where it should?

Bread leaves the shelf in many ways, and a small loss every day goes unnoticed. So each night someone weighs what is left, and the system works out what should be there:

> left from yesterday + baked − sold − drawn by flour customers − delivered − thrown away

The difference is shown before saving, and a large one is marked in red. The figures going into this sum need to be honest as well, so the baker records each batch and **someone else confirms it**. Not even the owner may confirm a batch they recorded.

![The nightly bread count](screenshots/bread-count.png)

### 2. Whose flour is it?

A customer's flour goes into the same store as the bakery's. The store may say 354 kg while 125 kg of it is owed back as bread. The home page subtracts one from the other, so the owner does not count on flour that is not theirs.

![The owner's home page, with the flour that is really the bakery's](screenshots/home.png)

### 3. Can the books be changed quietly?

The screens check permissions, but screens can have mistakes, so the database refuses too:

- **Triggers** block editing or deleting saved prices and log entries.
- An invoice keeps the price, the bakery's details and the payment accounts **as they were when it was issued**.
- Nothing financial is deleted. It is cancelled, by someone with permission and with a written reason.
- Invoice numbers come from one locked counter, so none is skipped or used twice.

### 4. Did the transfer really arrive?

A payment from an institution waits until the accountant finds it in the bank's app, then confirms or rejects it. A transfer number works **once**, even when it is typed with spaces, dashes or Arabic digits. If an institution pays more than it owes, the rest becomes credit and goes to its next invoice.

![An institution's account statement](screenshots/statement.png)

### 5. Will it work with floury hands and a queue at the door?

- The common weights are large buttons, so a usual cash sale is **two taps**.
- Tapping "save" twice on a slow connection makes one sale: each form carries a one-time token.
- Phones that type ٦٫٥ instead of 6.5 are understood.
- Every screen works at 375 pixels wide, with tables turning into cards.

<img src="screenshots/sell-phone.png" alt="Selling on a phone" width="280">

## Decisions worth explaining

| Decision | Why |
| --- | --- |
| Livewire, no separate API | One application to deploy and secure, for one bakery. |
| Tests on MySQL, not SQLite | SQLite has no true `decimal`, and here every gram and agora counts. |
| Stock is the sum of its movements | No balance can be typed over, so every kilo has a reason. |
| Demo data made through the real services | The demo week obeys every rule of the system, and so tests it too. |
| A server script tried on an empty Ubuntu | Each change to the deployment is rehearsed in CI before it reaches a server. |

## Bugs that taught something

- **The demo week that travelled in time.** The first version of the demo data cancelled a sale before it had been issued. Each record was valid alone; only their order was wrong. The week is now an agenda carried out by the clock, and a test checks that time only moves forward.
- **The test that failed now and then.** The same week used PHP's shared random generator, and the Faker library resets that generator whenever one of its objects is freed. It showed up only when the whole suite ran on a fresh copy of the project. The demo data now has a generator of its own.
- **The paid invoice that asked for money.** Taking the screenshots for this page showed a fully paid invoice still printing "pay by transfer to...". A school could have paid twice. The rule now lives in one place, used by the paper, the screen and the WhatsApp message.

## What is missing

- **The internet.** If the connection drops, selling stops. The plan is a paper book for those hours and a way to enter its sales afterwards.
- **Three more phases:** donated and subsidised bread, workers and wages, and reports.
- **A real bakery.** The rules come from my understanding of how such bakeries work, and only daily use will show which of them are wrong.
