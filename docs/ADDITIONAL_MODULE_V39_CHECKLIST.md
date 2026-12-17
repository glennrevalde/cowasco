# ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v39.xlsx of 17 December 2026 (version 82): requirements checklist

This maps the request of the workbook (its picture and the notes beside it) to the code that implements it and the
tests that exercised it.

Status: **Done** means built, reachable from the menu, and run in the tests and in a browser.

There is no migration in this version; see `UPGRADE_v82.txt`.

## 1. What the workbook holds

| Where | What | Read as |
|---|---|---|
| Picture (rows 2 to 35) | The Loan Accounts Center of cowasco.g-smart.net (`p=loan.accounts`), user GLENN TAJANLANGIT: the title, Export to Excel, Import Loans, Applications, Release, Help; the toolbar; the grid; the footer "623 loan(s), 461 past due" | the page as it is |
| A box "Filter:" drawn on the picture, beside the title | where the filter goes | a filter beside the title |
| Notes O18 to O20, with an arrow to the box | "Claude, please put a filter : > Open Loans > Closed Loans" | two choices: Open Loans and Closed Loans |
| Note R23, with an arrow to "Open Loans" | "Not yet fully paid loans" | Open Loans: current, past due, restructured (the loans the page listed so far) |
| Note R24 | "Fully Paid Loans (The user can still view the Ledger of the member" | Closed Loans: the fully paid loans, with their ledgers still opened from the page |
| Found in the program | The page listed the open loans; a fully paid loan was reachable only through the toolbar's Filter > Status > Fully paid, which nobody would look for. Loan statuses: current, past due, restructured (open); paid ("Fully paid"), renewed ("Renewed (paid by a new loan)"); written off; cancelled. | |

## 2. Requests

| # | Request | Status | How | Where | Tests |
|---|---|---|---|---|---|
| 1 | A filter beside the title | Done | "Filter:" with two buttons beside the title (a control beside the title of the page bar); on a phone under the title, the two buttons sharing its width | `modules/coop/loan_accounts.php`; `views/layout.php` (title_after); `assets/css/app.css` | e2e v82 "beside the title: Filter: with Open Loans and Closed Loans"; in a browser at 1366, 768 and 390 on the COWASCO copy |
| 2 | Open Loans: not yet fully paid | Done | status current, past due, restructured; chosen when the page opens (the same list as before) | `modules/coop/_loan_ledgers.php` la_status_where('open') | cases_v82 test 2 (every open loan and no other); e2e v82 "Open Loans lists the loans not yet fully paid"; COWASCO copy: 623 |
| 3 | Closed Loans: fully paid | Done | status paid or renewed (paid off by a new loan), with the date each closed beside its status | `app/Loans.php` PAID_STATUSES; la_status_where('closed'); the Account No. cell | cases_v82 tests 1 and 2 (a loan paid off at the counter, a renewed loan, a payoff voided then paid again); e2e v82 "Closed Loans: ... the fully paid loans only", "Fully paid and the date"; COWASCO copy: 11 (7 fully paid, 4 renewed) |
| 4 | The ledger of a closed loan can still be viewed | Done | Ledger, Internal Ledger and View Schedule of the toolbar on any loan; Collection only on an open loan; the Internal Ledger adds nothing to a closed loan; the loan's Loans button back to the Closed Loans | `modules/coop/loan_accounts.php`, `modules/coop/_loan_ledgers.php` | cases_v82 test 1 (the three forms and the printout of a paid and of a renewed loan); e2e v82 "Ledger of the closed loan", "Internal Ledger: nothing computed", "printed", "its Loans button goes back"; in a browser: the Ledger dialog of 01-6-0000101 (Fully paid) on the COWASCO copy; the 11 closed loans' Internal Ledgers computed to today add nothing |
| 5 | The filter keeps the search and the other filters | Done | the buttons set the Status box of the search form, which reloads the rows; the address follows | `assets/js/savings.js` | in a browser: Closed Loans then Past due, Cancelled, Renewed, reload, Open Loans; e2e v82 "searched as you type" |
| 6 | The Status box agrees with the buttons | Done | its choices in three groups (open, closed, other); a choice marks Open Loans or Closed Loans, or neither | `modules/coop/loan_accounts.php`; la_scope() | cases_v82 test 2 (la_scope of every status); e2e v82 "the Status box: Past due and Matured under Open Loans, ..." |
| 7 | Print and Export to Excel follow the filter | Done | their heading names it ("Closed loans (fully paid)"); the Excel file has a Closed on column | `modules/coop/loan_accounts.php` | e2e v82 "Print of the Closed Loans", "Export to Excel of the Closed Loans" |
| 8 | User's Manual | Done | "Open Loans and Closed Loans" with two pictures; the grid, Filter and Export rows; the page's two pictures taken again | `views/manual/chapters/13-cooperative.html` | opened in a browser at 1366 and 390, every picture loads, nothing wider than the screen |

## 3. Checked

- The two new harness tests and the new end-to-end section fail on the version 81 code and pass on version 82.
- On a copy of the COWASCO data (cowasco_company_006 of 11 December, brought to the current database version) in
  Chromium at 1366, 768 and 390 pixels: Open Loans 623 (478 past due on 17 December), Closed Loans 11; Collection
  greyed and the Ledger on for a closed loan; the Status box marking the buttons; no page wider than the screen, no
  script error, no PHP warning.
- The search index of the manual rebuilt; only the Loan Accounts Center's entry changed.
