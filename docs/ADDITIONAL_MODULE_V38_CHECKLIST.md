# ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v38.xlsx of 13 December 2026 (version 81): requirements checklist

This maps the requests of the workbook (its three pictures and the notes beside them) to the code that implements
them and the tests that exercised them.

Status: **Done** means built, reachable from the menu, and run in the tests and in a browser.

There is no migration in this version; see `UPGRADE_v81.txt`.

## 1. What the workbook holds

| Where | What | Read as |
|---|---|---|
| Picture 1 (rows 2 to 34) | Edit Installment Invoice INS-00001 on cowasco.g-smart.net (`p=cust.installments&a=edit&id=6377`): a line GRP-WFH - Work... (Laptop + mouse + backpack) 1 x 41,488.00, Tax VAT12 (12%); Installment: 12 Months, Monthly, first due 01/13/2027; Downpayment "5,488.00 , . It is a payment applied to this invoice: it is changed in Receive Payments."; Amount 46,466.56, Less: Downpayment 5,488.00, Net 40,978.56, Monthly Payment Due 3,414.88 | the downpayment shown fixed although its payment is gone (", ." where its number was) |
| Notes N28, N29 (arrow from the Downpayment) | "Claude when the advance payment is deleted in the Installment Invoice / This downpaymnet should be available for editing and not locked for editing" | once the downpayment's payment is deleted, the downpayment is edited on the invoice again |
| Picture 3 (rows 38 to 70) | the same form with the line's Tax on ZR (0%): Amount 41,488.00, Less: Downpayment 5,488.00, Net 36,000.00, Monthly Payment Due 3,000.00 | what the user expected |
| Picture 2 (rows 76 to 107) | Installment Invoice INS-00001 after saving: "Installment invoice saved. 12 monthly amortizations of 3,414.88"; Subtotal 41,488.00, Tax 4,978.56, Total 46,466.56, Open balance 46,466.56; Paid 0.00, Due now 5,488.00 | the tax kept on save; the downpayment unpaid (its payment deleted) |
| Notes O73 to O75 (arrows from the Tax box and to the saved invoice) | "Claude, please check the editing / Eventhough I edited the tax to Zero 0%, the result still has a Tax in it / and the amortization is different, it includes tax" | the Tax chosen on the line must be what is saved, and the amortizations follow it |
| Found in the program | GRP-WFH is an item group. A group line is saved as its items plus a price variance line; each item kept its own tax code (VAT12), only the variance took the Tax of the line. The form computes the tax of the line on the whole group, so form and saved invoice disagreed. The downpayment was shown fixed whenever the plan had one, without looking at its payment. | |

## 2. Requests

| # | Request | Status | How | Where | Tests |
|---|---|---|---|---|---|
| 1 | The tax edited to ZR (0%) is saved: no tax on the invoice | Done | The Tax of a group line goes to every item of the group and its price variance | `app/ItemGroups.php` expand(); `modules/txn/_common.php` parse_item_lines() | cases_v81 test 1 (ZR, VAT12, no Tax box, empty Tax box, the edit keeps the line ids, the books, Sales by Item Group); e2e v81 "saved with ZR (0%)", "every item of the group saved ZR", "Edit again: the group line shows ZR" |
| 2 | The amortizations without the tax | Done | savePlan() builds the schedule from the saved total; with no tax, 41,488.00 less 5,488.00 = 36,000.00 in 12 of 3,000.00 | `app/Installments.php` | cases_v81 test 3 ("the amortizations without the tax: 3,000.00", "they add up to 36,000.00"); e2e v81; in a browser: "Installment invoice saved. 12 monthly amortizations of 3,000.00" |
| 3 | Items of a group taxed differently are not flattened by an edit | Done | A group whose items carry different taxes opens item by item on the form, with a note; "View by item group" says the line's Tax goes to all | `app/ItemGroups.php` mixedTax(), formMode(), viewSwitch(); `modules/txn/page.php` | cases_v81 test 2; in a browser at 1366 and 390 |
| 4 | The downpayment editable once its payment is deleted | Done | downState(): fixed only while its payment is applied to the invoice; otherwise the form shows How (Not received yet, Received now, From a payment already received, No downpayment) and Amount, with the reason in a yellow note | `app/Installments.php` downState(), savePlan(); `modules/customers/_installments.php` | cases_v81 test 3 (deleted, void, taken off the invoice, keep, later, receive, none, apply); e2e v81 "Edit: the downpayment can be edited again" |
| 5 | Saving an edit does not drop an unpaid downpayment by itself | Done | "Not received yet" is chosen at first with its amount; a form opened while it was paid sends "keep" | same | cases_v81 test 3 ("keep" keeps the downpayment) |
| 6 | A deleted payment lets go of the invoice | Done | Txn::delete() clears installment_plans.downpayment_txn_id of a deleted customer payment; a link left by an earlier deletion reads "Its payment was deleted." | `app/Txn.php`; `app/Installments.php` | cases_v81 tests 3 and 4; e2e v81 "the invoice lets go of it" |
| 7 | The stray ", ." after the downpayment | Done | The fixed downpayment names its payment ("paid by PMT-…") only when there is one | `modules/customers/_installments.php` | cases_v81 tests 3 and 4; e2e v81 |
| 8 | The invoice and the schedule show an unpaid downpayment | Done | "Not yet received" under Less: Downpayment; "(not yet received)" on the schedule page; Due now includes it | `modules/customers/_installments.php`, `modules/customers/installments.php` | cases_v81 test 3; e2e v81 "View: the downpayment Not yet received" |
| 9 | User's Manual | Done | "When the downpayment's payment is deleted" with two pictures; the Tax of a group line | `views/manual/chapters/05-customers.html` | opened in a browser at 1366 and 390, both pictures load |

## 3. Checked

- The four new harness tests fail on the version 80 code and pass on version 81.
- The workbook's case was rebuilt on a copy of the COWASCO data (Abadiano, Apolinario Jr.; GRP-WFH at 41,488.00 +
  VAT12; downpayment 5,488.00 received, then its payment deleted) and edited in a browser to ZR, as in the workbook:
  saved with Tax 0.00, Total 41,488.00 and 12 monthly amortizations of 3,000.00.
- The form at 1366, 768 and 390 pixels wide: no sideways scrolling, no script errors.
