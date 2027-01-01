# Case study: Tannour

A management system for a baladi bakery in Gaza. It is a learning and portfolio project by Musab Darwish, and it has not been used in a real bakery yet. The bakery in the screenshots is made up.

## Why a bakery

Because of the war, baladi bakeries have spread across Gaza, and people depend on them. I wanted to build something that answers a need in my own community, and this one is close to everybody.

It also turned out to be a harder problem than a shop with a price list:

- Bread is sold **by weight**, so every sale is a measurement.
- Some customers bring **their own flour** and take bread for it over several days.
- Shelters, schools and community kitchens order large amounts and **pay later**, or ahead.
- Charities **sponsor** flour or bread, and want to see where it went.
- The working day starts **before dawn**, not at midnight.
- Many payments are **bank transfers**, which somebody has to find in the bank's app.

## Seven problems and what the system does about them

### 1. Did all the bread go where it should?

Bread leaves the shelf in many ways, and a small loss every day goes unnoticed. So each night someone weighs what is left, and the system works out what should be there:

> left from yesterday + baked − sold − drawn by flour customers − delivered − thrown away

The difference is shown before saving, and a large one is marked in red. The figures going into this sum need to be honest as well, so the baker records each batch and **someone else confirms it**. Not even the owner may confirm a batch they recorded.

![The nightly bread count](screenshots/bread-count.png)

### 2. Whose flour is it?

Customers' flour, and flour from a sponsor, go into the same store as the bakery's. The store may say 1,840 kg while 125 kg of it is owed back to customers as bread and 117 kg belongs to a sponsor. The home page subtracts both, so the owner does not count on flour that is not theirs.

![The flour in the store, and how much of it is really the bakery's](screenshots/flour.png)

### 3. Can the books be changed quietly?

The screens check permissions, but screens can have mistakes, so the database refuses too:

- **Triggers** block editing or deleting saved prices and log entries.
- An invoice keeps the price, the bakery's details, the payment accounts and the name of whoever took an institution's bread **as they were when it was issued**.
- Nothing financial is deleted. It is cancelled, by someone with permission and with a written reason.
- Invoice numbers come from one locked counter, so none is skipped or used twice.

### 4. Did the transfer really arrive?

A payment from an institution waits until the accountant finds it in the bank's app, then confirms or rejects it. A transfer number works **once**, even when it is typed with spaces, dashes or Arabic digits. If an institution pays more than it owes, the rest becomes credit and goes to its next invoice. Credit never waits beside a debt: whenever money comes free, from a payment, a cancelled order or a cancelled invoice, it pays the oldest unpaid invoice at once. Money paid ahead for an order waits for that order, and the order form says which part of the credit is kept for orders, so nobody counts it twice.

![An institution's account statement](screenshots/statement.png)

### 5. Will it work with floury hands and a queue at the door?

- The common weights are large buttons, so a usual cash sale is **two taps**.
- Tapping "save" twice on a slow connection makes one sale: each form carries a one-time token.
- Phones that type ٦٫٥ instead of 6.5 are understood.
- A shelter that orders the same bread every day gets its next order, like the last, in one tap, and the form warns when it already has an order for that day.
- Every screen works at 375 pixels wide, with tables turning into cards.

<img src="screenshots/sell-phone.png" alt="Selling on a phone" width="280">

### 6. What does a kilo really cost?

A bakery that only follows the street's price finds out it was losing money when the money runs short. Working out the cost sounds simple, but much of the flour baked here is not the bakery's:

- The cost comes from what was **baked**, not what was bought, at the average price paid for each material.
- Customers' and sponsors' flour cost the bakery nothing. So flour is divided over **the bakery's own bread** only, while salt, yeast, gas, rent and wages are divided over **all** the good bread, because every loaf used the oven and the hands.
- Bread burnt in the oven stays inside the cost: it is part of what a good kilo costs.

In the made-up bakery a kilo cost about 4.18 shekels in November and sold for 5.62 on average, across shop, subsidised and institution prices. December's first 24 days, below, look cheaper only because wages count on the day they are paid, and the last two weeks' wages are not paid yet. The report says so whenever a period is not whole months, and the home page compares whole months only: it draws the two figures month by month, and raises an alert when a month's cost rises more than a set percentage over the month before.

![The cost of a kilo, worked out step by step](screenshots/cost.png)

### 7. Bread that someone else paid for

A sponsor may give flour, fuel or money, and wants to know what became of it. Each initiative keeps two balances: its **flour**, which its batches use, and its **bread**, which those batches add and which handouts and subsidised sales take away. With two balances, the same flour is never subtracted twice, once when baked and again when sold.

- Free bread goes to a named receiver, with an optional photo kept where only the initiative's managers can see it.
- When bread is short, a subsidised initiative can limit each person to a weight per day. The cashier types the person's ID number, but the system keeps only a keyed fingerprint of it (HMAC). The fingerprint includes the initiative and the day, so nobody can follow a person from one day to the next, and it is deleted after a week.
- The sponsor's report lists places and weights, without the receivers' names or photos.

![An initiative's flour, bread and money](screenshots/initiative.png)

## Decisions worth explaining

| Decision | Why |
| --- | --- |
| Livewire, no separate API | One application to deploy and secure, for one bakery. |
| Tests on MySQL, not SQLite | SQLite has no true `decimal`, and here every gram and agora counts. |
| Strict models in the tests | An N+1 query, a field dropped because it is not fillable, or a column read that was never loaded fails the tests. Only there: on a running site, a path the tests miss must not become an error page. |
| Stock is the sum of its movements | No balance can be typed over, so every kilo has a reason. |
| Demo data made through the real services | Two months of demo life obey every rule of the system, and so test it too. |
| The shop's sales apart from the institutions' deliveries | An institution's bread is paid for later. Counted with the shop's cash, one school's order made a quiet day look busy, so the home page, its chart and the sales report keep the two apart. |
| A debt limit refuses the order, not the delivery | The limit counts what an institution owes with the orders it has open, so it bites when the bakery agrees to bake, not when the van is at the door with bread already baked. |
| A payroll is frozen when approved | A later change to a wage or to attendance cannot change what a worker was paid. A mistake is cancelled with a reason, and the period approved again. |
| Alerts worked out when the page opens, not stored | An alert goes away by itself once its cause is fixed, and there is nothing to keep in step. |
| Charts drawn on the server, without a library | Nothing extra to download, the bakery's own colours, and a table of the figures under each chart for screen readers. |
| A server script tried on an empty Ubuntu | Each change to the deployment is rehearsed in CI before it reaches a server. |

## Bugs that taught something

- **The demo week that travelled in time.** The first version of the demo data cancelled a sale before it had been issued. Each record was valid alone; only their order was wrong. The week is now an agenda carried out by the clock, and a test checks that time only moves forward.
- **The test that failed now and then.** The same week used PHP's shared random generator, and the Faker library resets that generator whenever one of its objects is freed. It showed up only when the whole suite ran on a fresh copy of the project. The demo data now has a generator of its own.
- **The demo that stopped the test's clock.** To play out two months, the demo data moves the clock from one moment to the next, and puts it back when it is done. It put it back to the real time, not to the time the test had frozen, so the rest of that test ran in the present and found no waste in a week that had some. It now puts back whatever clock it found.
- **The credit that waited beside a debt.** To check the new split of an institution's credit on the order form, I cancelled an order a shelter had paid ahead, while the shelter still owed money. The screen showed both side by side: a debt of 4,587 shekels, and 50 shekels of credit that nobody had used. Credit was applied when an invoice was issued or a payment came in, but not when a cancellation set money free. Until the next invoice, the statement and the WhatsApp reminder would have asked for money already paid, and the credit could even have been refunded to an institution that owed. Credit is now applied whenever credit or debt appears: a delivery, a payment, a transfer confirmed or rejected, a cancelled order or a cancelled invoice.
- **The paper book that could never be entered.** Walking through an outage that lasted the night, the paper book refused the first page. Two rules met: a shift still open from an earlier working day takes no new cash until it is closed, and a page goes into the shift that was open when it was sold. Closing the shift first would have left the book with no shift to go into, so its sales would never reach the records, and the drawer would show cash from nowhere. The book's cash was in that drawer already, so the book now goes into such a shift, and the screens say to enter it before the close.
- **The sign-in form that signed no one in.** Writing a script to retake these screenshots, the browser could not sign in: the form went out as a plain page request. The login view had two roots, the demo's role cards or the form, and Livewire binds `wire:submit` only inside its root element, so without demo mode the form was outside it. Every test passed, because a Livewire test calls `login()` directly, never through the browser. The view now has one root, and a test reads the page as the browser gets it and checks the form is inside the component.
- **The payroll approved on New Year's morning.** After that, I walked every screen in a real browser as each role, sent every form and answered every confirmation. On the first morning of the year it approved the week that ended that day, before anyone had come in. The rule said a payroll waits until its period is over, but the check let the last day through: a daily worker's last day went unpaid, and its attendance was locked. A payroll now waits on its last day until that day's attendance is in, which still lets a daily wage be paid at the end of its day.
- **The paid invoice that asked for money.** Taking the screenshots for this page showed a fully paid invoice still printing "pay by transfer to...". A school could have paid twice. The rule now lives in one place, used by the paper, the screen and the WhatsApp message.

## What is missing

- **The internet.** If the connection drops, the system stops. The cashier writes sales in a numbered paper book, and once the connection is back each page is entered at the time written on it, so it lands in its shift and its bread count. If it was already down when the morning began, the shift is opened afterwards at the time work started, with a written reason, and the shifts report says so. A page entered after its bread count was saved cannot change that count, so it shows under it, with what the difference would have been. The system itself still cannot sell offline, on purpose: invoice numbers, duplicate transfers and locks all live on the server.
- **A live demo.** The project is shown here, and runs on your own machine in a few minutes ([Run it](../README.md#run-it)). The server scripts are ready and rehearsed in CI on an empty Ubuntu, but no server runs them.
- **A real bakery.** The rules come from my understanding of how such bakeries work, and only daily use will show which of them are wrong.
