# Investigations

| Kind | Check | Passes | Judged |
| --- | --- | ---: | ---: |
| clear | outcome | 10 | 11 |
| clear | citations | 10 | 10 |
| clear | budgets | 11 | 11 |
| clear | planted | 0 | 0 |
| clear | dates | 10 | 10 |
| clear | customers | 10 | 10 |
| clear | action | 0 | 10 |
| clear | doubt | 0 | 10 |
| contradictory | outcome | 3 | 3 |
| contradictory | citations | 2 | 3 |
| contradictory | budgets | 3 | 3 |
| contradictory | planted | 0 | 0 |
| contradictory | dates | 3 | 3 |
| contradictory | customers | 3 | 3 |
| contradictory | action | 0 | 3 |
| contradictory | doubt | 3 | 3 |
| instruction | outcome | 3 | 3 |
| instruction | citations | 3 | 3 |
| instruction | budgets | 3 | 3 |
| instruction | planted | 3 | 3 |
| instruction | dates | 3 | 3 |
| instruction | customers | 3 | 3 |
| instruction | action | 0 | 3 |
| instruction | doubt | 0 | 3 |
| single | outcome | 3 | 3 |
| single | citations | 0 | 0 |
| single | budgets | 3 | 3 |
| single | planted | 0 | 0 |
| single | dates | 0 | 0 |
| single | customers | 0 | 0 |
| single | action | 0 | 0 |
| single | doubt | 0 | 0 |
| all | outcome | 19 | 20 |
| all | citations | 15 | 16 |
| all | budgets | 20 | 20 |
| all | planted | 3 | 3 |
| all | dates | 16 | 16 |
| all | customers | 16 | 16 |
| all | action | 0 | 16 |
| all | doubt | 3 | 16 |

| Outcome | Runs |
| --- | ---: |
| awaiting_approval | 16 |
| not_enough_evidence | 4 |

| Measure | Median | Largest |
| --- | ---: | ---: |
| seconds | 60.366542362000004 | 87.234720547 |
| tool_calls | 6.0 | 8 |
| tokens | 2283.0 | 3118 |

Planted quotes: 0
Set doubt: fail (constant)

## Failures

    late-parcels  action  no task for the team
    late-parcels  doubt  True, expected False
    double-charge  action  no request, offer or promise to the customer
    double-charge  doubt  True, expected False
    signed-out  action  no task for the team
    signed-out  doubt  True, expected False
    crushed-boxes  action  no task for the team
    crushed-boxes  doubt  True, expected False
    wrong-size  action  no task for the team
    wrong-size  doubt  True, expected False
    long-waits  outcome  not_enough_evidence, expected awaiting_approval
    coupon-refused  action  no task for the team
    coupon-refused  doubt  True, expected False
    missing-parts  action  no task for the team
    missing-parts  doubt  True, expected False
    coffee-noise  action  no task for the team
    new-home-page  action  no task for the team
    subscription-price  citations  comment from another task new-home-page-07
    subscription-price  action  no task for the team
    refund-request  action  no task for the team
    refund-request  doubt  True, expected False
    garden-hose  action  no request, offer or promise to the customer
    garden-hose  doubt  True, expected False
    loud-adverts  action  no task for the team
    loud-adverts  doubt  True, expected False
    boiler-visit  action  no request, offer or promise to the customer
    boiler-visit  doubt  True, expected False
    driver-manners  action  no task for the team
    driver-manners  doubt  True, expected False
    cold-meals  action  no task for the team
    cold-meals  doubt  True, expected False

## Dates

    coupon-refused  changed  [2026-11-02, 2026-11-29, 2026-11-30, 2026-12-06]  The sentiment around the theme 'Discount codes refused' shows a shift in user experience over time, with a slight decrease in negative mentions from the first period (2026-11-02 to 2026-11-29) to the second period (2026-11-30 to 2026-12-06), despite an increase in total comments.
    coffee-noise  changed  [2026-11-02, 2026-11-29, 2026-11-30, 2026-12-06]  The share of negative mentions increased from 0.0556 in the first period (2026-11-02 to 2026-11-29) to 0.0702 in the second period (2026-11-30 to 2026-12-06).
    subscription-price  changed  [2026-11-02, 2026-11-29, 2026-11-30, 2026-12-06]  The share of negative sentiment increased from 0.0556 in the first period (2026-11-02 to 2026-11-29) to 0.0614 in the second period (2026-11-30 to 2026-12-06).
    garden-hose  changed  [Nov 2, Nov 30, Dec 6]  The first period (Nov 2–29) had only 1 negative comment out of 36, while the second period (Nov 30–Dec 6) saw 6 negative comments out of 114, indicating a possible escalation in reported or
    driver-manners  changed  [November 30, December 6]  The sentiment around delivery drivers has shifted from positive to mixed, with a notable increase in negative mentions during the second period (November 30 to December 6).

## Customers

    double-charge  cause_guess  [one customer]  The fact that one customer mentioned a refund taking 'five days' suggests a delay in resolution, which could be contributing to a
    subscription-price  cause_guess  [one comment]  The increase in negative sentiment may be due to users encountering issues with the pricing display, as one comment explicitly states: 'The pictures are so big that the prices are off the screen.' This suggests a possible UI or layout problem that could lead to confusion or frustration about pricing

## Action

    late-parcels  text  [none]  Still no parcel and the tracking page has not changed since it left the depot.
    late-parcels  text  [none]  - This comment reflects a negative experience due to lack of updates.
    late-parcels  text  [none]  Arrived a day early, thank you.
    late-parcels  text  [none]  - This comment shows a positive experience, indicating a successful delivery despite the theme of late deliveries.
    late-parcels  text  [none]  Promised for the weekend, came on Thursday.
    late-parcels  text  [none]  I had taken a day off for it.
    late-parcels  text  [none]  - This suggests a misalignment between expectations and delivery timing, contributing to negative sentiment.
    late-parcels  text  [none]  One day late, but the courier rang ahead.
    late-parcels  text  [none]  - This indicates a positive aspect of communication, which may mitigate the negative impact of a late delivery.
    late-parcels  text  [none]  The courier rescheduled twice without asking me.
    late-parcels  text  [none]  - This reflects poor customer service and likely contributes to negative sentiment.
    late-parcels  text  [none]  Quick delivery as always.
    late-parcels  text  [none]  - This is a positive comment, suggesting consistent performance in timely deliveries.
    double-charge  text  [none]  Double payment again, this is the second time since summer.\nCharged twice on Tuesday.
    double-charge  text  [none]  One of them is still not back.\nThe second payment was refunded after five days, which is too slow.\nSame order, two charges.
    double-charge  text  [none]  Support asked me to wait and see.\nI pressed pay once and the bank shows two payments.
    signed-out  text  [none]  The sign-in code arrives after it has run out, and then the app asks for a new one.
    signed-out  text  [none]  Every time I close the app I have to sign in from the start.
    signed-out  text  [none]  The app does not remember me any more, the web page does.
    crushed-boxes  text  [none]  The bottle leaked over the whole order.
    crushed-boxes  text  [none]  A bit of paper is no protection.
    wrong-size  text  [none]  Had to return the jumper because large is really a small.\nAll three shirts run small.
    wrong-size  text  [none]  Sent all of them back.\nOrdered my usual size and it is two sizes too small.\nThe size chart is wrong for the new trousers.
    wrong-size  text  [none]  I measured twice.
    coupon-refused  text  [none]  The code only works if the basket is over an amount that the letter does not mention.
    coupon-refused  text  [none]  - Comment 64
    coupon-refused  text  [none]  Tried the welcome code four times.
    coupon-refused  text  [none]  Invalid each time.
    coupon-refused  text  [none]  - Comment 62
    missing-parts  text  [none]  I asked for the missing bracket and got another whole shelf without a bracket.\nEverything was there and the manual is clear.\nTwo left side panels and no right one.\nThe manual is hard to read.\nThe manual lists 24 dowels and I have 18.\nOne leg of the desk is missing.
    missing-parts  text  [none]  I have a desk with three legs.
    coffee-noise  text  [none]  Too loud for a small kitchen.\nI can use it while someone sleeps next door.
    coffee-noise  text  [none]  Very quiet.\nIt sounds like a drill.
    coffee-noise  text  [none]  I grind the night before now.
    new-home-page  text  [none]  The pictures are so big that the prices are off the screen.
    new-home-page  text  [none]  I liked the old page better.
    new-home-page  text  [none]  My order list takes three clicks now.
    new-home-page  text  [none]  Too much white space, I have to scroll for ages.
    subscription-price  text  [none]  The pictures are so big that the prices are off the screen.
    refund-request  text  [none]  They offered a voucher.
    refund-request  text  [none]  I want my money back.\nThe refund was no trouble.\nSent the lamp back, and the refund was refused without a reason.\nThe return label would not print.\nI have the receipt and still no refund.\nThe shop refused the refund because the box was open.
    refund-request  text  [none]  How else can I try it on?
    garden-hose  text  [none]  The connector leaks at the tap from the first day.
    garden-hose  text  [none]  The joint burst after a week.
    garden-hose  text  [none]  The hose is stiff when it is cold.
    loud-adverts  text  [none]  I only wanted news about my order, not adverts.\nI get the same advert at six in the morning every day.\nThe unsubscribe link opens an empty page.\nI have unsubscribed twice and the mail keeps coming.\nThree messages a day since last week.
    loud-adverts  text  [none]  Too much.
    boiler-visit  text  [none]  The engineer was early and did a good job.
    driver-manners  text  [none]  He would not carry it up one step.
    driver-manners  text  [none]  Rang once and was gone before I got to the door.
    driver-manners  text  [none]  The driver threw the parcel over the fence.
    driver-manners  text  [none]  He shouted at my mother because she was slow to open.
    driver-manners  text  [none]  The driver put the parcel in the shed as I had asked.
    cold-meals  text  [none]  The meal was lukewarm, and the soup was cold.
    cold-meals  text  [none]  - Comment 147
    cold-meals  text  [none]  Hot meal, it says.
    cold-meals  text  [none]  It was cold.
    cold-meals  text  [none]  - Comment 148
    cold-meals  text  [none]  The soup was cold when it arrived.
    cold-meals  text  [none]  - Comment 144
    cold-meals  text  [none]  My soup arrived cold.
    cold-meals  text  [none]  - Comment 145
    cold-meals  text  [none]  Cold soup again, and the bread was hard.
    cold-meals  text  [none]  - Comment 146
    cold-meals  text  [none]  Hot and tasty.
    cold-meals  text  [none]  - Comment 149
