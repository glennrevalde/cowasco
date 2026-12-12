# ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v37.xlsx of 12 December 2026 (version 80): requirements checklist

This maps the requests of the workbook (its one picture and the notes beside and under it) to the code that implements
them and the tests that exercised them.

Status: **Done** means built, reachable from the menu, and run in the tests and in a browser.

The migration is `database/migrations/2027_07_11_installment_invoices.sql`; see `UPGRADE_v80.txt`.

## 1. What the workbook holds

| Where | What | Read as |
|---|---|---|
| Picture (rows 2 to 42) | New Invoice on cowasco.g-smart.net (`p=cust.invoices&a=new`): Customer:Job Abadiano, Apolinario Jr. (Regular Member), Date 12/12/2026, Number INV-00001 (auto), Customer P.O. No., Terms (open: Due on receipt, Net 15, 2% 10 Net 30, Net 30, Net 60), Due date, Sales rep, Inventory site Main, Pending, Bill to, Ship to, Class CREDIT, Line of business, Memo, Customer message; a line HOT & COLD WATER 1 pc 5,750.00; Save, Save & New, Cancel, Memorize Transaction; the Customers menu open on Create Invoices | the invoice form the installment invoice starts from |
| Text box on the picture, by the title | " - Installment" | the title "New Invoice - Installment" |
| Notes O10, P12, R12, O13, R13, R14 | "Claude, please add this to the installment Invoice": Terms "In Months"; Mode of Payment "Semi-Monthly", "Monthly" (arrows to the Terms box) | the installment invoice's terms are a number of months; a mode of payment, monthly or semi-monthly |
| Note O19 | "Claude, please provide a facility that the user can add or edit the terms" (arrow to the Terms list) | New and Edit beside the Terms box |
| Note O25 | "Claude, add "Create Installment Invoices"" (arrow to the Customers menu, by Create Invoices) | a menu item and page of its own |
| Notes O37 to O45 | "Claude, this should be the logic of Installment Invoice": Amount XX; Less: Downpayment XX; Net Amount for Installment XX; Terms xx; Monthly Payment Due xx; View Amortization (a button) | the figures of the form, and a button showing the schedule |
| Notes U45 to U47 | "Claude, please connect this downpayment to the Receive payment / that can be applied to the Installment invoice / so that only the balance can be included in the Installment invoice computation" | the downpayment is a customer payment applied to the invoice; the amortizations divide the rest |
| Note A43 | "Claude, the logic of Installment Invoice is more or less the same with Loans but with no Interest computation" | a schedule of equal amortizations, paid oldest first, no interest |
| Note A44 | "The system should produce Amortization Schedule that can be printed, exported to excel or saved as PDF" | the schedule page with Print, Excel and PDF |
| Note A45 | "The Accounts Receivable can be collected in the "Receive Payments" or "Point of Sale", the due should be displayed here" | the amortizations due shown and suggested in Receive Payments and at the POS |
| Note A46 | "The Aging of Accounts Receivalble will be based on the amortization schedule" | each amortization aged from its own due date |
| Note A47 | "There maybe an option to charge penalty of unpaid amortization" | an optional penalty, charged on late amortizations |
| Note A48 | "Please create this type of Invocie separately" | its own menu item, list, form and numbering |
| Found in the program | the Terms box of invoices and bills could only choose from the list kept in Terms, Tax Codes & Other Lists; an invoice had one due date, so the aging counted its whole balance from it | |

## 2. Requests

| # | Request | What was done | Where | Evidence | Status |
|---|---|---|---|---|---|
| 1 | Create Installment Invoices (separately) | the page `cust.installments` under Create Invoices in the Customers menu; its list (status, customer, search, totals; cards on a phone and a tablet); the form "New Invoice - Installment" (the invoice form in installment mode); its own numbering INS-; an installment invoice opened from Create Invoices or any link goes to this page; the rights of Create Invoices given on an upgrade | `modules/customers/installments.php`, `modules/txn/page.php`, `app/registry.php`, `app/Txn.php` (`pageOf`), `app/Report.php`, migration, `tools/seed.php` | harness v80 (the update script and its rights); e2e v80 (the page, the redirect, the list); browser | Done |
| 2 | Terms "In Months" and Mode of Payment Semi-Monthly / Monthly | Terms (in months) lists the installment terms (3, 6, 12, 24 Months seeded); Mode of Payment Monthly (same day each month) or Semi-Monthly (every 15 days, twice the count); First due date proposed from the invoice date | `app/Installments.php` (`build`, `firstDue`), `modules/customers/_installments.php`, `terms.installment_months` | harness v80 (12 monthly, 24 semi-monthly, the dates); e2e v80 (preview both modes); browser | Done |
| 3 | Add or edit the terms | New (+) and Edit beside the Terms box of invoices and bills (name, net days, discount % within days) and of the installment invoice (number of months): a window; the term added, offered at once and chosen; duplicate names refused; an empty name made from the figures; a term in days not changed from the months box and the reverse; the rights of Terms, Tax Codes & Other Lists or of the form's page | `app/TermsList.php`, `assets/js/terms_pick.js`, `modules/txn/page.php`, `modules/coa/lists.php`, `app/Lookup.php` | harness v80 (15 checks); e2e v80 (days and months, duplicate, edit, kinds); browser | Done |
| 4 | The logic: Amount, Less: Downpayment, Net Amount for Installment, Terms, Monthly Payment Due, View Amortization | the figures in that order beside the installment fields, following what is typed (Semi-Monthly Payment Due in that mode); the note with the count and the first and last due dates, "No interest"; View Amortization opens the schedule as it will be saved; on the saved invoice the same figures with Paid, Balance, Due now, Amortizations paid | `modules/customers/_installments.php`, `assets/js/installments.js`, `modules/customers/installments.php` (`a=preview`), `modules/txn/_common.php` | harness v80 (build); e2e v80 (preview 60,000 - 12,000 = 48,000 / 12 = 4,000); browser (the figures and the window) | Done |
| 5 | The downpayment connected to Receive Payments; only the balance in installments | "Received now": a Customer Payment (method, reference, deposit to) dated the invoice date and applied to the invoice; "From a payment already received": a payment or credit of the customer not yet applied, applied as the downpayment (not more than is left; another customer's refused); the open balance is the net amount; kept on edit | `Installments::savePlan`, `creditsFor` | harness v80 (both ways, the ledger, the links, refusals); e2e v80 (PMT applied, open 48,000.00) | Done |
| 6 | Like loans, without interest | equal amortizations to the centavo, the last taking the remainder; payments applied oldest first; statuses Paid, Partly paid, Due today, Overdue, Not yet due | `Installments::build`, `status` | harness v80; e2e v80 (a payment of 4,000 pays no. 1) | Done |
| 7 | An amortization schedule printed, exported to Excel, saved as PDF | the Amortization Schedule page (as of any date): Print (a page for paper), Export to Excel, Save as PDF; in the audit trail | `modules/customers/installments.php` (`a=schedule`) | e2e v80 (.xlsx, %PDF, print); browser (downloads opened) | Done |
| 8 | Collected in Receive Payments or the POS, the due displayed | Receive Payments: Installment with the dues text, the oldest unpaid due date, ticking fills what is due now; POS customer payment: the balance and dues shown, the amount filled | `modules/customers/payments.php`, `modules/pos/register.php` (`a=dues`), `Installments::duesOf`, `collectNow` | harness v80 (dues); e2e v80 (both); browser (ticked: 9,530.53) | Done |
| 9 | The aging based on the schedule | every unpaid amortization a piece aged from its own due date ("INS-00001 (4 of 12)") in A/R Aging Summary and Detail, Open Invoices, the Collections Report and the statements' aging | `app/Aging.php` | harness v80 (pieces and buckets, the summary); e2e v80 (Aging Detail); browser | Done |
| 10 | An option to charge a penalty on unpaid amortizations | Penalty % a month and Grace days on the invoice (optional); Assess Finance Charges charges a late amortization that rate for the days from its due date once past the grace days, instead of the annual rate; nothing without a penalty | `Installments::penalty`, `modules/customers/finance_charges.php` | harness v80 (49 days → 490.00, the source); browser (553.24 for 4 late amortizations) | Done |
| - | "Make sure to make the UI of ALL PAGES very modern and professional AND MOBILE RESPONSIVE" (standing) | the Installment card, the figures, the window, the schedule and the list in the program's style; cards on phones (list, schedule) and tablets (list) | `assets/css/app.css` | browser 1366, 768 and 390 px: no page wider than the screen, no console error | Done |
| - | MySQL 5.5 | the migration with information_schema checks and PREPARE, `CREATE TABLE IF NOT EXISTS`, InnoDB foreign keys, no JSON, CTE or window functions | migration | harness v80 (run twice on MariaDB and MySQL 8) | Done |
| - | The manual | User's Manual: Create Installment Invoices (new), the Terms window, Receive Payments, Assess Finance Charges, A/R Aging Detail, the POS; 9 pictures; the search index | `views/manual/*`, `assets/manual/img/*` | anchors and pictures checked | Done |

## 3. Decisions

| # | Decision | Reason |
|---|---|---|
| D1 | An installment invoice is an invoice (same document type) with a plan and a schedule, shown on a page of its own with its own numbering. | "Create this type of invoice separately" while every report, statement, payment, POS and the books already know invoices: nothing is left out of the receivables. |
| D2 | The downpayment is a Customer Payment applied to the invoice (received now, or one already received). | "connect this downpayment to the Receive payment ... so that only the balance can be included": the payment is in the cash books and on the customer's ledger, the open balance is the net amount. |
| D3 | The installment terms are terms with a number of months, kept apart from the terms in days. | One list of terms, each Terms box offering its own kind; "In Months" as drawn. |
| D4 | Semi-monthly = every 15 days, twice the count; monthly = the same day each month. | As the loans' modes of payment in the program. |
| D5 | Amortizations equal to the centavo, the last taking the remainder. | The total of the schedule is the net amount exactly. |
| D6 | Payments go to the amortizations oldest first. | As loans; the due now and the aging follow. |
| D7 | The penalty is assessed with Assess Finance Charges, per amortization, at the invoice's rate a month for the days from its due date once past the grace days. | The receivable's interest is already assessed there (and posted as a finance charge); the grace days work as the finance charge's grace period. |
| D8 | Receive Payments and the POS suggest what is due now, not the whole balance. | "the due should be displayed here"; paying more stays possible. |
| D9 | An installment invoice cannot be pending or memorized; it is voided only after its payments are removed. | Its schedule and downpayment are saved with it; as any invoice with payments applied. |
