# Commerce Delivery Promise

Order cutoffs, ship dates and delivery windows for Drupal Commerce: "Order
within 2 hours 14 minutes to ship today. Arrives Tue 2 Dec – Thu 4 Dec.",
worked out from business days, holidays, handling, lead and transit times,
correct on cached pages, and stored on each order when it is placed.

- Project page: https://www.drupal.org/project/commerce_delivery_promise
- Issues: https://www.drupal.org/project/issues/commerce_delivery_promise


## Contents of this file

- Introduction
- Requirements
- Installation
- Configuration
- Usage
- API
- Architecture
- Troubleshooting
- FAQ
- Maintainers


## Introduction

A shopper deciding between two stores often decides on "when will it get
here?". Answering that honestly takes more than a number of days:

- an order cutoff, after which orders are handled the next business day;
- the business days and public holidays of the warehouse, including
  holidays that move every year and a short Christmas Eve;
- handling time, a made-to-order lead time, and a longer lead time when an
  item is out of stock;
- the transit time of the shipping method, counted on the days carriers
  deliver.

This module combines them into a ship date and a delivery window for a
product, an order item, a cart, a shipment and an order, and shows them:

- on product pages, with a countdown to the cutoff;
- on the cart page, for the whole cart and, when they differ, each item;
- in checkout, per shipment, and next to each shipping option;
- on placed orders and shipments, from what was stored when the order was
  placed, so later changes never rewrite what a customer was told, and in
  order receipts through a template variable and tokens (see *Usage*);
- in tokens for emails and the checkout completion message.

The countdown stays right on pages served from any cache, including
Drupal's internal page cache for anonymous visitors, which ignores max-age.

Calendars come from the [Business Calendar](https://www.drupal.org/project/business_calendar)
module, so any country's holidays work: it ships checked presets for the
United States, England and Wales, and Canada, and rules to build any other.


## Requirements

- Drupal 11.3 or later, or Drupal 12.
- PHP 8.3 or later.
- [Drupal Commerce](https://www.drupal.org/project/commerce) 3.3 or later,
  or 4: Commerce, Order, Product and Store; Cart and Checkout for the cart
  summary and the checkout pane. Drupal 12 needs Commerce 4, which has no
  stable release yet (the module is tested against its development branch).
- [Business Calendar](https://www.drupal.org/project/business_calendar).
- Optional: [Commerce Shipping](https://www.drupal.org/project/commerce_shipping)
  for transit times per shipping method, promises per shipment and estimates
  next to shipping options; [Commerce Stock](https://www.drupal.org/project/commerce_stock)
  for backorder lead times. Both are used when installed and never required.
  Neither supports Commerce 4 yet, so on Drupal 12 the module runs without
  them until they do.


## Installation

Install as you would normally install a contributed Drupal module:

```
composer require drupal/commerce_delivery_promise
drush en commerce_delivery_promise
```

See [Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules)
for more.


## Configuration

1. Give administrators the *Administer delivery promises* (a restricted
   permission: it changes what every customer is promised) and *Administer
   business calendars* permissions.
2. Create a business calendar with the days and hours orders are handled:
   *Configuration > Region and language > Business calendars*. Importing a
   holiday preset and adjusting it is the quickest start.
3. Go to *Commerce > Configuration > Store > Delivery promises*
   (`/admin/commerce/config/store/delivery-promises`) and add a policy:
   - **Applies to**: every store, or selected ones; optionally only some
     product variation types (leave gift cards and downloads out).
   - **Orders and handling**: the business calendar; the order cutoff, a
     24-hour time on the store's clock; whether the cutoff moves earlier
     on days the calendar closes first (the calendar's closing time is read
     on the store's clock too); the handling time in business days; a default
     backorder lead time. Keep the calendar in the same time zone as its
     stores: the status report warns when it is not, because opening hours
     written for another zone close at the wrong time of day.
   - **Transit**: the fewest and most business days in transit, and the
     calendar they are counted on if carriers deliver on other days. With
     Commerce Shipping, each shipping method can have its own.
   - **Display**: when the countdown shows, how many days of cutoffs each
     page carries, and the date and time formats (translatable), including
     the format of dates on placed orders, which should carry the year.
     With Commerce Shipping, whether checkout shows the delivery estimate
     under each shipping option.
   - **Preview**: what a customer would be promised at any date and time,
     with the settings as entered, before saving.
4. For made-to-order or backordered items, tick *Delivery lead time* among
   the traits of a product variation type (*Commerce > Configuration >
   Products > Product variation types*). Its variations get *Lead time* and
   *Backorder lead time* fields, in business days.
5. Place the promise where you want it:
   - Product pages: the *Delivery promise* field of the product variation
     display, shown by default. The cart and checkout's order summary show
     the order's promise instead, so the field is left out of their
     *Cart* and *Summary* view modes.
   - Checkout: the *Delivery promise* pane, on the review step by default.
   - Placed orders: the *Delivery promise* field of the order display, and
     of the shipment display with Commerce Shipping, both shown by default.

The first enabled policy, from the top of the list, that applies to a store
decides its promises. Policies are configuration: export and deploy them.
They name stores and shipping methods by UUID, so they apply wherever those
share their UUIDs.


## Usage

**On the storefront.** Product pages say "Order within 3 hours 20 minutes
to ship today. Arrives Wed 2 Dec – Fri 4 Dec.". The countdown shows when the
cutoff is within the policy's countdown hours; further away it says "Ships
tomorrow." or "Ships on Mon 7 Dec.". Without JavaScript the page says "Order
by 14:00 CST on Mon 30 Nov to ship the same day.", which is true whenever it
is read.

**Emails and messages.** These tokens give the promise stored on an order:

- `[commerce_order:delivery-promise]`: "Promised to ship on Tue 1 Dec 2026.
  Promised to arrive between Thu 3 Dec 2026 and Mon 7 Dec 2026."
- `[commerce_order:delivery-ship-date]`, `[commerce_order:delivery-earliest]`,
  `[commerce_order:delivery-latest]` and `[commerce_order:delivery-window]`,
  each with an optional date format: `[commerce_order:delivery-ship-date:html_date]`
  or `[commerce_order:delivery-ship-date:custom:l j F]`. Use a format without a
  time of day: dates have none, so named formats such as `long` end in
  "- 00:00".

Use them in the order type's receipt subject, in the checkout *Completion
message* pane, or in any module that sends mail with tokens. The receipt
template also receives a `delivery_promise` variable. Commerce's own receipt
template shows it per shipment when Commerce Shipping is installed; without
Commerce Shipping, print it in your theme's receipt template:

```twig
{{ delivery_promise }}
```

**From the command line.**

```
drush delivery-promise:explain ACME-TEE-M --at="2026-12-24 13:30"
drush delivery-promise:order 42
drush delivery-promise:audit --from=2026-11-01 --to=2026-11-30
```

`explain` lists the next deadlines for a variation (by ID or SKU) and what an
order before each gets, with the inputs that decided it. `order` shows what an
order was promised. `audit` compares promised ship dates with when shipments
actually shipped (or orders were completed) and lists the late and overdue
ones, counting calendar days (a Friday promise shipped on Monday is three days
late); add `--all` for every order and `--format=json` for scripts. Without
`--from` and `--to` it covers the last 30 days, counted in the default store's
time zone. Canceled orders and shipments are left out. Commerce's *Default*
order workflow completes an order the moment it is placed, so its completed
time says nothing about shipping: without Commerce Shipping, those orders are
listed as having no shipping record. Use the *Fulfillment* workflow, or
Commerce Shipping, to audit them.

The status report warns when no policy is enabled, a store has no policy, a
calendar cannot be used, a calendar is kept in another time zone than the
stores of its policy, a policy fails validation, or a shipping method in a
policy no longer exists.


## API

**Calculating.** The `commerce_delivery_promise.calculator` service
(`\Drupal\commerce_delivery_promise\DeliveryPromiseCalculatorInterface`,
autowirable) calculates promises:

```php
$calculator = \Drupal::service(DeliveryPromiseCalculatorInterface::class);
$result = $calculator->forPurchasable($variation);
$result = $calculator->forOrderItem($order_item);
$result = $calculator->forOrder($cart);
$result = $calculator->forShipment($shipment, NULL, $shipping_method);

if ($result->hasPromise()) {
  $segment = $result->getTimeline()->current();
  $segment->deadline;          // \DateTimeImmutable: order before this...
  $segment->shipDate;          // CalendarDate: ...and it ships this day,
  $segment->deliveryEarliest;  // and arrives between these days
  $segment->deliveryLatest;    // (NULL when no transit time is known).
}
else {
  $result->getReason();        // no_policy, excluded, backorder_unknown,
                               // calendar_error, incomplete, empty,
                               // subscriber_error (a subscriber threw),
                               // invalid_settings (a policy setting or
                               // lead time saved out of range),
                               // or a subscriber's own reason.
}
```

Every method takes the instant the order would be placed (`$at`, default
now) and returns a `PromiseResult`, never throwing for a configuration
problem. A result's timeline lists the promise for each coming deadline;
results for a whole hold their parts as children (`order_item:ID`,
`shipment:ID`). Results carry the cacheability of everything they were
calculated from; anything rendered from one needs the max-age
`$timeline->secondsUntilChange($now)` as well. Pages that may be cached for
anonymous visitors should render through the renderer below, which keeps
the text right in the browser.

**Rendering.** `commerce_delivery_promise.renderer`
(`\Drupal\commerce_delivery_promise\Render\PromiseRenderer`) builds the
countdown element (`build()`), a whole with its parts (`buildSummary()`) and
a stored promise (`buildStored()`). The templates are
`commerce-delivery-promise.html.twig`,
`commerce-delivery-promise-summary.html.twig` and
`commerce-delivery-promise-stored.html.twig`.

**Changing promises.** Two events, named by their classes, documented with
examples in `commerce_delivery_promise.api.php`:

- `PromiseInputsEvent`: change one line's calendar, time zone, cutoff,
  handling, lead, backorder or transit time, or withhold its promise. This
  is where per-warehouse cutoffs from an ERP go.
- `PromiseAlterEvent`: change or withhold a calculated promise, for a line,
  a shipment or a whole.

Each knows its purpose (`display`, `placement` or `simulation`), so a
subscriber can make a live ERP call only when an order is placed.

**Stored promises.** `\Drupal\commerce_delivery_promise\StoredPromises`
reads what an order was promised: `forOrder()`, `forShipment()`,
`forOrderItem()` and `all()`. The order's `delivery_promise` base field
holds one item per scope (order, shipment, order item) with the ship date,
the delivery window, the cutoff the order beat, a backorder flag and the
inputs. An order item whose quantity is split across shipments has one item,
promised as a whole when its last part is (the latest ship date and window,
the shipments listed in its inputs); its dates are `YYYY-MM-DD` strings, so
Views can sort and filter on them (filter on *Scope* = `order` for whole
orders). The field cannot be edited through forms, REST or JSON:API.


## Architecture

**A promise is a step function of the order time.** An order placed before
a business day's cutoff is handled that day; after it, the next business
day. So a line's promise is constant between consecutive cutoffs and
changes at each one. The calculator represents this as a *timeline*: the
segments from now until a horizon, each "order before this instant and it
ships on this day and arrives between these days". Everything else follows
from that model.

**The rules for one line** (`Engine\TimelineBuilder`), in the store's time
zone (or the one a subscriber gives the line):

- An order is received on the first business day, on or after the day it
  is placed, whose cutoff it beats. The cutoff is the configured wall-clock
  time, moved earlier to the calendar's closing time on a day it closes
  first, when that option is on. Both are wall-clock times on the store's
  clock, so a calendar kept in another zone never shifts a cutoff its hours
  do not reach; the status report points out the mismatch.
- It ships the handling time plus the item's lead time, plus its backorder
  time when backordered, in business days after it is received, counted the
  `WORKDAY()` way (0 ships the same day).
- It arrives the fewest to the most transit business days after it ships,
  counted on the transit calendar. No days in transit means the first day
  carriers deliver on or after the ship day, never a day they do not.
- A backordered item without a backorder time gets no promise, rather than
  a wrong one.

Business days, holidays and opening hours come from Business Calendar's
calculator; all date arithmetic is on time-zone-free calendar dates, and
deadlines are real instants, so daylight saving changes cannot shift a day.
A cutoff at a wall time that does not exist on the day clocks spring forward
passes at the instant they change; one that happens twice when they fall
back is its first occurrence.

**Wholes are combined from lines** (`Engine\TimelineAggregator`). A cart or
shipment is complete when its last line ships, so at any order time it
ships on the latest of the lines' ship dates and arrives within the latest
of their windows. It can only change at the union of the lines' deadlines,
so the combined timeline has one segment per distinct deadline, with
neighbors that promise the same merged. A cart with items from two
warehouses counts down to whichever cutoff actually changes what the
customer is told. One line without a promise leaves the whole without one,
and the parts that have one are listed instead.

**Correct on every cache.** A promise depends on time, and pages are cached:

- The HTML carries a sentence that never becomes false ("Order by 14:00 CST
  on Mon 30 Nov to ship the same day") and a `data-delivery-promise`
  attribute with the next deadlines, their ship dates and pre-formatted,
  translated labels.
- A small script (`js/delivery-promise.js`) picks the segment for the time
  and writes the countdown and the relative day ("today", "tomorrow" in the
  store's time zone, or the date when the visitor is on another calendar day
  than the store). It moves to the next segment when a cutoff passes, so HTML
  from any cache stays right. It does not trust the visitor's clock; see
  *Clock and caches* below.
- On product pages the promise is a placeholder with a max-age that ends at
  the next cutoff, so the dynamic page cache keeps the page and the promise
  alone is rebuilt.
- Drupal's internal page cache ignores max-age but honors an `Expires`
  header, so `PageCacheExpirySubscriber` sets `Expires` on anonymous pages
  to the last deadline their promises carry. Proxies and CDNs take their
  lifetime from `Cache-Control`, which sites that purge by cache tag often
  set to a year, so `SharedCacheLifetimeMiddleware` (outside the page cache,
  so it sees cached pages too) lowers `max-age`, `s-maxage` and
  `Surrogate-Control` (also `CDN-Cache-Control` and
  `Cloudflare-CDN-Cache-Control`) to what is left until that
  last deadline, never raising a shorter one. The pages that carry promises
  are the only ones touched, marked by an `X-Delivery-Promise-Expires`
  header. Until then the cached page is served and the script keeps it
  right; after it, a fresh page carries fresh deadlines.
- Results depend on the policy, the calendars, the product, the store and
  whatever subscribers declare, so saving any of them refreshes every page
  that showed the promise. Commerce Stock's local storage invalidates a
  product when its stock changes.
- A subscriber's shorter max-age is kept on anonymous pages too: the page
  expires with it, and with a max-age of 0 (a live lookup that nothing
  invalidates) the internal page cache does not keep the page and shared
  caches get no lifetime for it.

**Clock and caches.** What the countdown can and cannot know:

- The page carries the server's time when it was built (`generated`). A
  browser clock behind it is behind by at least the difference, and the
  script counts from the corrected time from then on. A page that may have
  been cached only proves a clock slow, never fast, and never by how much
  more than the page's age, so when the clock is behind by more than two
  minutes the script leaves the server's sentence, which is true at any
  time, instead of a relative claim it could get wrong.
- Pages built for each request (the checkout review step) are marked
  `fresh`, uncacheable, and give the server's exact time, so the script
  corrects a slow or a fast clock both ways. The remaining error is the time
  the page took to arrive.
- The checkout pane checks again on the server when the step is submitted:
  if a cutoff passed while the customer read the page (for the order, or for
  a shipment or item listed beside it), the order is not placed, the
  estimate is updated and they are told it changed. So a stalled tab, a
  wrong clock or a script that did not run cannot place an order under a
  promise that had stopped being true. The stored promise is always the
  server's, for the placed time.
- With a payment step the order is placed in the next request, after the
  review step. When the promise for the placed time is not the one the
  review step showed (a cutoff passed in between, or the last unit in stock
  went to someone else), the customer is told on the completion page, with
  the new dates.
- Offsite payments store the promise for the time the gateway returns or
  notifies, so a customer who paid at 13:58 and whose gateway called back
  at 14:03 is promised the next day, and told so when they return.
- Drupal's internal page cache ignores cache contexts. On a multi-store site
  that picks the store per anonymous visitor on one URL (a cookie or the
  visitor's country), visitors can be shown the first visitor's store's
  promise, as they can be shown its prices; use the page cache only where
  the URL decides the store.

**Accessible.** The countdown is a `role="timer"` element: screen readers
read it when asked and do not announce its minute ticks. When a cutoff
passes and the promise itself changes, the new promise is announced once,
politely, through `Drupal.announce()`; several promises changing at once are
announced as one message. Nothing relies on color.

**Stored at placement, never rewritten.** At the `place` transition, after
Commerce has set the placed time and before the order is saved, the promise
for that instant is written into the order's `delivery_promise` field, in
the same save. An order that already holds a promise stored for its own
placed time is never recalculated, however often it is saved or re-placed; a
copy of a placed order (a reorder or clone module) carries the original's
promise but has a placed time of its own, so it is promised afresh.
Placing an order never fails because of a promise: errors are logged and
the order is placed without one.

**Optional integrations stay optional.** The Commerce Stock subscriber and
the Commerce Shipping rates subscriber are registered by the module's
service provider only when those modules are installed; everything else
checks for the entity types it needs. Shipping methods are matched by
entity, so any shipping method plugin works.

**No work on ordinary requests.** Nothing runs unless a page shows a
promise, a cart is built or an order is placed. A product promise takes
about 2 ms with warm calendar caches, a 50-line cart from three warehouses
about 50 ms (see the performance test).


## Troubleshooting

**No promise appears.** Check the status report: no enabled policy, a store
no policy covers, or a calendar that cannot be used all stop promises. Then
run `drush delivery-promise:explain SKU`: it prints the policy and inputs,
or the reason there is no promise (`backorder_unknown` means an item is out
of stock and neither it nor the policy has a backorder lead time).

**The promise is a day off.** Run `drush delivery-promise:explain SKU
--at="YYYY-MM-DD HH:MM"` for the moment in question and
`drush business-calendar:check CALENDAR DATE`. The cutoff is read in the
store's time zone, and so is the calendar's closing time; check that zone,
the calendar's hours and its holidays.

**A cached page shows an old promise without JavaScript.** That text is the
"order by" sentence, which stays true; the countdown needs JavaScript. The
page cache lets the page go when its last deadline passes.

**A CDN or reverse proxy serves old pages.** The module shortens
`Cache-Control` (`max-age`, `s-maxage`), `Surrogate-Control` and
`CDN-Cache-Control` and `Cloudflare-CDN-Cache-Control` on pages that carry
promises to what is left of the
policy's horizon (14 days by default), however long the site or its CDN
module set them. A page without a promise keeps its lifetime. If an edge
still serves an old page, check that its integration does not set its own
header after Drupal's response (the module's middleware runs outside the
page cache, but a reverse proxy configuration can override anything).

**A subscriber's change does not show.** Results are cached with the page;
add a cache tag to the event and invalidate it when your data changes.


## FAQ

**Does it work for my country?**
Yes. Holidays and opening hours are Business Calendar data, with checked
presets for the United States, England and Wales, and Canada, and rules for
any other calendar. Dates use translatable formats in the page's language;
every sentence goes through Drupal's translation system, in PHP and in the
script, in any word order and in right-to-left languages.

**Several warehouses?**
Give each a business calendar, and set each line's calendar, time zone and
cutoff from a `PromiseInputsEvent` subscriber. Carts combine them correctly.

**Which time zone is a cutoff in?**
The store's. The calendar decides which days are business days and when
the warehouse closes, as wall-clock times that are read on the store's clock
too. A store may select its own zone, so one calendar can serve stores in
different zones; keep its hours in the zone the warehouse works in.

**Does it book delivery slots?**
No. Commerce Timeslots lets customers choose a time slot; this module works
out the dates a store can promise.

**Can carriers' own delivery dates be used?**
Not in 1.0: estimates use the policy's transit times. A `PromiseAlterEvent`
subscriber can replace them with dates from a carrier.

**What happens to promises already made when I change a policy?**
Nothing. Placed orders keep what they were promised; only new promises
change.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
