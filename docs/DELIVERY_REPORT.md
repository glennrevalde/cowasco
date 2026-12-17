# Delivery report: integrated Multipurpose Cooperative + Water Billing system

One new application built from `cooperative_system (3).zip` (the G-SMaRT Integrated Cooperative System) and
`WaterBillingSystemImport (2).zip` (the stand-alone water-billing program). `accounting-system 2.zip` was not used.
The two original projects are unchanged; this is a separate project and a separate database. This report says what
was implemented and what was executed; every claim of a working feature points at a test that ran.

## 1. Definition of done

| Item | Status | How it is met | Evidence |
|---|---|---|---|
| One application | Done | the cooperative system is the host; the water program runs inside it as the Water Billing module (`water/`), sharing bootstrap, database connection, session, login, menu and permissions | `docs/WATER_INTEGRATION_DESIGN.md` |
| One Party Master | Done | every water-service account belongs to a party; suppliers are cooperative vendors with parties; nothing is merged by name (Identity Review decides) | E2E 7.2b, harness 43, 53 |
| One authoritative inventory ledger | Done | the cooperative item master and stock; water purchases, receipts and adjustments are retired in favour of the cooperative pages; field issuance and meter sales move the same stock | E2E 7.3, harness 54 |
| One general ledger | Done | every water event posts once through `app/WaterPosting.php` -> `Txn::save` / `Posting`; the former water journal is kept read-only and never re-posted | E2E 7.1, `docs/POSTING_EXAMPLES.md` |
| One access and navigation model | Done | one login, one side menu (no second Accounting, Inventory or Membership section), roles and page access for every page | `docs/MENU_MAP.md`, E2E 7.4b |
| Water-billing operations fully retained | Done | readings, tariffs, periods, bills, SOA, one-time / installment / recurring bills, discounts, collections, corrections, disconnection, reports | `docs/RETAINED_REPLACED_MATRIX.md`; tariff baseline 0 differences |
| Historical balances reconciled | Done for the supplied data; methodology tested with legacy transactions | the supplied water database has no bills, receipts, journal lines or stock yet; the opening-balance method is proven on a fixture of legacy bills and journals | `docs/RECONCILIATION_REPORT.md`, `tests/water/RESULTS_LEGACY_LEDGER_FIXTURE.md` |
| No duplicate posting, no lost records | Done | event keys make every posting idempotent; the migration verifies every copied table row for row and a second run writes nothing | E2E duplicate/concurrency checks; rehearsal |
| What cannot be migrated safely is kept read-only | Done | former accounting, inventory, A/P, access and savings tables as `legacy_*`; the former membership register read-only unless its import is chosen | `docs/MAPPING_CROSSWALK.md` |

## 2. What was built, by section of the prompt

**0 Inputs.** Both codebases were read in full before the integration (entry points, routing, schemas, posting,
party/member master, inventory, permissions, prints, reports, settings, tests). The result is plain PHP 8.1+, PDO,
MySQL 5.5+/MariaDB, Apache/XAMPP; all new SQL is written for MySQL 5.5 and was checked against its limits.

**1 Replacement authority.** Accounting, A/R, A/P, treasury and statements: the cooperative ledger (water GL pages
retired after every water event was mapped to cooperative postings). Inventory and purchasing: the cooperative
item master, stock, vendors and purchasing (water inventory pages retired; issuance and meter sales kept as
cooperative stock transactions). Membership and people: the cooperative Party Master and membership (water member
forms replaced by water-service accounts linked to parties). Water operations: the water engine kept as it was.

**2 Identity.** `members` of the water database became `water_accounts` (the cooperative owns `members`), one party
each, with the crosswalk `party_crosswalk`. One party can hold several water accounts; the Open Account form searches
the parties on file and stops on a probable duplicate. The Party / Member Center has a Water tab; confidential member
details stay behind their permission. A water customer is never made a member.

**3 One posting engine.** `app/WaterPosting.php` is the only place water events reach the ledger. Accounts come from
the bill codes, the collection policy, the cashier's user account and the Water group of Module Default Accounts;
nothing is assumed, and a bill code whose A/R is not a receivable or whose credit is not income/liability is refused
with the reason (`WaterPosting::mappingProblems()`). A posted bill is an invoice against the party's customer; a
receipt is one payment applied to the bills it settles; penalties are finance charges; corrections void and replace
with a link (`reversal_of_id`); issuances are inventory adjustments. Every document carries its event key, source,
branch class, the Water Utility line of business, the user and the audit trail. Documents of water events can be
changed only by the water module (the cooperative payment, credit memo and POS screens do not offer them). The
Water Utility line of business gives the water statements and keeps the consolidated ones from counting twice.

**4 Inventory.** Inventory bill codes are linked to items of the one item master (the migration makes the items);
opening stock from the former stock ledger is brought in at cut-over; Material Issuance issues and returns at
average cost; a meter sold on a bill takes the stock out with its cost of goods sold.

**5 Cooperative modules.** All of them remain and pass their 54-case suite (members, shares, savings, time deposits,
loans with approvals, charges, waivers, teller, passbooks, patronage refund, ISC, CDA, A/R, A/P, POS, assets,
banking). The Consolidated Party Statement shows the water bills, collections and adjustments in their own section,
without netting them against other obligations or equity.

**6 Migration and safeguards.** `tools/create_target.php` copies the cooperative database into a new target and
verifies it; `tools/migrate_water.php` brings in the water database in nine restartable, idempotent phases with a dry
run, a pre-flight, crosswalks, an exceptions list, a verification table and the opening-balance method that never
re-posts history; `tools/rollback_water.php` undoes a failed rehearsal. Users and roles keep the former operators'
page access. Server-side page and endpoint authorization, CSRF tokens, parameterized SQL, row locks, idempotency keys
and the immutable audit trail apply to both domains. Messages: the water pages keep their confirmation modals and
show notices in the shared style; refusals say what to do.

**7 Acceptance tests.** See `docs/TEST_EVIDENCE.md` (all PASS, with the problems found and fixed).

**8 Delivery.** The items below.

## 3. Deliverables

| Required | Where |
|---|---|
| Complete source codebase | the delivered ZIP (this folder) |
| Production-safe SQL schema and ordered migrations | `database/schema.sql`, `database/triggers.sql`, `database/migrations/*.sql` (oldest first; the water one is `2026_12_01_water_billing.sql`) |
| Importable databases | `database/accounting_system_clean.sql` (every table and set-up list, the water billing set-up included, no transactions) and `database/accounting_system.sql` (the same with sample data: the sample company, the sample cooperative and a sample water utility made through the water pages); written by `tools/export_sql.php`, rebuilt with `tools/install.php --water-starter` / `--water-demo` |
| Mapping / crosswalk documentation | `docs/MAPPING_CROSSWALK.md`, `docs/WATER_MIGRATION.md` (field by field); the former program's export files: `docs/WATER_IMPORT_FILES.md` |
| Configuration template | `config/config.example.php` (no secrets; the delivered `config/config.php` holds XAMPP defaults and no password) |
| Seeded roles and default accounts | `tools/install.php` / the migrations: 17 roles with page rights, the chart and module default accounts including the Water group (`docs/DEPLOYMENT_XAMPP.md` §2); `tools/water_starter.php` points the Water group at water accounts of the chart for a new installation |
| Install / run commands for a new XAMPP machine | `docs/DEPLOYMENT_XAMPP.md` §2 |
| Deployment / migration instructions | `docs/DEPLOYMENT_XAMPP.md` §3-4, `docs/WATER_MIGRATION.md` |
| File-change inventory | `docs/FILE_CHANGE_INVENTORY.md` |
| Features retained / replaced matrix | `docs/RETAINED_REPLACED_MATRIX.md` |
| Screen / menu map | `docs/MENU_MAP.md` |
| Sample posting examples | `docs/POSTING_EXAMPLES.md` (read from the ledger after the end-to-end test) |
| Accounting reconciliation report | `docs/RECONCILIATION_REPORT.md` |
| Migration exceptions list | `docs/MIGRATION_EXCEPTIONS.md` |
| Test evidence | `docs/TEST_EVIDENCE.md`, `tests/coop/RESULTS*.md`, `tests/water/RESULTS_*.md`, `tests/water/evidence/` |
| Disclosed limitations | section 4 below |

## 4. Remaining limitations (disclosed)

1. **Billing history.** The supplied water database holds 6,888 accounts, rates and settings but no bills or
   receipts; its transfer of historical balances is proven on a fixture of legacy transactions
   (`tools/dev/water_legacy_fixture.php`, 37 checks PASS). The billing history comes in the former program's export
   files instead (Account Master and Billing Master of 3 July 2026), which Data Import Management imports end to end
   (`docs/WATER_IMPORT_FILES.md`, 48 checks PASS): 69,366 bills and 57,187 receipts as history, the open balances in
   the ledger. 6,541 bills whose payment evidence does not reconcile (receipts that also paid other months, Payment
   Flag without a receipt) stay in Review for the cooperative to decide; they are held out of the opening balances.
2. **Identity Review is manual.** The rehearsal queued 1,920 possible duplicate pairs (mostly one person with
   several connections recorded as separate "members" in the former program, e.g. "LEAH D. 1" / "LEAH 2"). They are
   decided one pair at a time on Parties > Identity Review; there is no bulk approval.
3. **The former membership register and savings** (361 members, 335 accounts, 28,713,513.24) are imported only on
   request (`--import-membership`), because the cooperative database may already hold them; the decision is the
   cooperative's. The import was tested twice on the rehearsal database (idempotent, rollback clean).
4. **Water receivable features the former program did not have are not added**: overpayments become change at the
   cashier (no credit balance on the water account), there are no customer deposits/prepayments applied to bills
   automatically, no VAT on water bills, and penalty waivers are the cashier's manual penalty/compromise amounts as
   before. Deposits can be billed with a bill code that credits a liability; their later application is a manual
   accounting entry.
5. **Meter replacement/transfer and owners/occupants**: the supplied water code and schema have no such records
   (no meter serials or occupant tables); they were not invented. Joint holders, addresses, contact channels,
   connection status and disconnection history are kept.
6. **The water pages keep their own page code and layouts**, styled to match the cooperative pages (shared shell,
   fonts, colours, raised surfaces, plain status labels) rather than rewritten into the cooperative page framework.
   They run the non-strict SQL mode they were written for; every ledger write they cause runs in strict mode.
7. **Water branches, segments and divisions** are no longer asked on the water forms (version 30): every water
   transaction takes the Class of the accounting books, chosen on the form, and the water business is the WU line of
   business. The branch, segment and division values already on file are kept, and Organization Units still opens
   for them, out of the menu.
8. **Tested environment**: Apache 2.4 + PHP 8.3 + MariaDB 10.11 on Linux. MySQL 5.5 itself and Windows XAMPP were not
   available to run; the SQL was checked against MySQL 5.5's rules (column types, defaults, one auto-timestamp per
   table, index lengths, no CTE/window/JSON), and the cooperative system's own MySQL 5.5 conventions were followed.
9. **Multi-company**: the water module installs per company database through the same upgrade script (the platform's
   System Updates runs it on every company), but the acceptance tests ran on a single company.
10. **Legacy water manuals**: the former PDF/DOCX manuals described retired pages; they were replaced by a manual
    generated from the updated in-app content (`tools/build_water_manual.py`), which is shorter than the former one.

## 5. Where to start

1. `docs/DEPLOYMENT_XAMPP.md`: install, or cut over from the two databases.
2. Log in as admin, finish the set-up the program asks for (Water Settings readiness, bill code accounts, cashier cash
   accounts), then decide the Identity Review pairs and the items of `docs/MIGRATION_EXCEPTIONS.md`.
3. `docs/MENU_MAP.md` for where everything is; the in-app User's Manual and the Water Help Center for procedures.

## 6. Version 30: the additional requests for the Water + Coop systems (v2)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v2.xlsx` is implemented in full; every request is mapped to
its code and its test in `docs/ADDITIONAL_MODULE_V2_CHECKLIST.md`. In short: dates typed as numbers; the member
grouping lists (savings group, address sub-group, account group, account class) with add, rename, switch off and
delete, the address sub-group shown and set in Water Billing; confirmation questions asked once, in the system's own
dialog; changes to saved journal entries with an explanation and a second user's approval (Chart of Accounts >
Journal Entry Changes); members described by their type on every name list and listed as customers; the
incremental member search on Savings Deposit / Withdrawal; the Class required on the cooperative teller, savings,
time deposit, batch, loan, waiver, restructure and penalty / accrual transactions and on every Water Billing form
that posts, in place of the branch, segment and division. The upgrade script is
`database/migrations/2026_12_20_member_lists_class_je_changes.sql`; `UPGRADE_v30.txt` says what to set up after it
(the classes, first of all).


## 7. Version 31: the additional requests for the Water + Coop systems (v3)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v3.xlsx` is implemented in full; every request is mapped to
its code and its test in `docs/ADDITIONAL_MODULE_V3_CHECKLIST.md`. In short: the Bill Codes edit dialog fully
visible with its saved accounts; the General Ledger balance on each account's normal side; the member's Water
Defaults, Customer Defaults and Vendor Defaults on the membership form, and one name for the member in every line of
business; the Savings Account Center, the Savings Transaction Center, Savings Account Transaction and the Time
Deposit Center in the layout of the cooperative's former program (toolbars, right-click menu, one transaction number
series, the transaction code as the basis of the entry, error corrections, cheque details, back entries, machine
validation, accrued interest withdrawals with CAIW); the transaction code set-up with the opposite account (GL or
the teller's cash), and the cash account of the user's profile; passbook printing with line numbers, the account name
and number on every page, the inside cover, the fold left blank and error corrections printed negative, with a reset
of the print line; and the official receipt without savings, share capital and loan payments. The upgrade script is
`database/migrations/2026_12_27_member_defaults_savings_center.sql`; `UPGRADE_v31.txt` says what to set up after it
(the tellers' cash accounts, the transaction codes and the passbook positions).

## 8. Version 32: the additional requests for the Water + Coop systems (v4)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v4.xlsx` is implemented in full; every request is mapped to
its code and its test in `docs/ADDITIONAL_MODULE_V4_CHECKLIST.md`. In short: the machine validation of the deposit /
withdrawal slip and of the loan payslip prints only its two lines (no title, address or page number), with top,
right, bottom and left margins set on Passbook Types; the passbook pages, reprints, footer and cover print on one
sheet each with only the passbook lines; Clear empties every field of Savings Account Transaction and a check
deposit takes its amount from the cheques; and Loan Collection is the Loan Collection Form of the former program
(OR Entry with the payment modes Cash, Check and Bank, the open loans with the amortization schedule and the
member's loan ledger, the amortization due details and the payment applied to the penalties, interest and principal
with Override Payment, Print to Passbook, Show Print Preview, Error Correct of an erroneous payslip, Update Passbook,
and the Loan Collections list by date range with Delete, Print and the class of the entry). The upgrade script is
`database/migrations/2027_01_03_loan_collection_error_correct.sql`; `UPGRADE_v32.txt` says what to set up after it
(the slip margins and the browser's print settings).

## 9. Version 33: the additional requests for the Water + Coop systems (v5)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v5.xlsx` is implemented in full; every request is mapped to
its code and its test in `docs/ADDITIONAL_MODULE_V5_CHECKLIST.md`. In short: Loan Collection and the Savings
Transaction Center are under the Teller menu, and every transaction of the teller on them is on the Daily Collection
& Disbursement Summary (by source, error corrections taken back, net cash equal to the drawer); choosing a member on
Member Disbursement works again; Loan Release is the Loan Release Form of the former program, with the Release Type
Cash or Cheque, the cash or bank account chosen and the deductions added, deleted or changed; the release is a
Banking transaction (a Cash Voucher of Banking, or a check of Write Checks) with its class and voucher ID, printed in
the former Cash / Check Voucher format and listed on Loans > Loan Release Vouchers; the Loan Release Statement follows
the former format without the schedule (P.B. No., yearly amortization totals, prepared and approved by); and the Loan
Accounts Center is the former center with Collection, Ledger, Internal Ledger, View Schedule, Update Passbook,
Refresh, Filter, Print and Search, the printable Loan Ledger Form (passbook view or every entry) and the Internal
Ledger with the additional interest and penalty of a past-due loan by the product's set-up. The additional interest
of the Internal Ledger is computed and shown, not posted: it is collected by raising the interest with Loan
Adjustments and Override Payment on Loan Collection. The upgrade script is
`database/migrations/2027_01_10_teller_menu_loan_release_vouchers.sql`; `UPGRADE_v33.txt` says what to set up after it
(the cash and bank accounts, the classes, the voucher ID series, the product's additional interest and the rights on
Loan Release Vouchers).

## 10. Version 34: the additional requests for the Water + Coop systems (v6)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v6.xlsx` is implemented in full; every request is mapped to
its code and its test in `docs/ADDITIONAL_MODULE_V6_CHECKLIST.md`. In short: the Capacity to Pay entries and the Credit
Investigation of a loan application are where the borrower's next loan starts (the updated data shows, the rest stays;
an income line without a source name is now saved); passbook printing follows the former program's Passbook Type
Setup: printing starts on line 1, Start Line Skip and No. of Line Skip leave the centre fold blank, after Max Lines the
next entry goes to line 1 of the next page after the header, all in tups; the loan passbook has its own design (header:
Loan Type, Term, Due Date; lines: Date, Reference No., Release, Loan Payment, Loan Balance, Interest Payment, Fines,
Teller ID; the release on line 1), separate from the savings passbook; and Passbook Types has a design facility for the
cover, header, body and footer in place of the former Crystal Report templates (fields, places, widths, alignment,
formats, any passbook size, condensed print, a live drawing, test pages), with the line numbers printed beside the
dates. Sheet3 (a screenshot of the restructure page with no note) was checked; a renewal or restructuring now starts
from the borrower's last Capacity to pay and investigation. The upgrade script is
`database/migrations/2027_01_17_passbook_designer.sql`; `UPGRADE_v34.txt` says what to set up after it (each passbook
type checked and saved, a test page, the passbook type of each product).

## 11. Version 35: the second v6 workbook (Sheet3)

The second workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v6.xlsx` (six screenshots with notes on Sheet3) is
implemented in full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V6B_CHECKLIST.md`. In
short: the Loan Application Center has a Delete button for each application never released (with its reason in the
audit trail; a released application stays); the validation window closes by itself once printed and the teller is back
on Savings Account Transaction (Loan Collection too); Savings Account Transaction is cleared for the next transaction
once the transaction is printed; a savings or loan passbook whose unprinted lines go on to the next pages prints them
all in one run, the print window asking "Turn the passbook to page 2" (3 and so on) between pages, with one
confirmation at the end; and a loan payment pays the penalties due, then the interest due, then the principal, the
whole payment going to the principal when no penalty and no interest is due. There is no migration: `UPGRADE_v35.txt`.

## 12. Version 36: the additional requests for the Water + Coop systems (v7)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v7.xlsx` (two screenshots with notes on Sheet1) is implemented in
full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V7_CHECKLIST.md`. In short: the new
page Chart of Accounts > Account Types adds account types of your own, such as Cash and Loans Receivable, each behaving
as one of the fifteen built-in types (so every module treats its accounts as before) and linked to a section of the
Statement of Cash Flows (cash and cash equivalents, operating, investing or financing), which takes its cash and its
sections from the types and ties to the cash accounts; every account type is a classification of its own on the Balance
Sheet and the Income Statement; a main account shows the total of its sub-accounts on the Chart of Accounts and on the
statements; and the new reports Balance Sheet Summary and Income Statement Summary show the main accounts only, each with
the total of its sub-accounts. One migration: `database/migrations/2027_01_24_account_types.sql` (`UPGRADE_v36.txt`).

## 13. Version 37: the additional requests for the Water + Coop systems (v8)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v8.xlsx` (four screenshots with notes on Sheet2) is implemented
in full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V8_CHECKLIST.md`. In short: Loan
Adjustments has a Print to Passbook option box, and a loan adjustment is now a line of the loan passbook (code AJ),
printed as soon as it is recorded or later with Update Passbook; the search box of the Loan Statement of Account lists
the borrowers with outstanding loans (name, loan product, loan no.), narrowed by each letter of a name, a loan no. or a
loan product typed (Loan Adjustments finds its loan the same way); and Interest on Share Capital and Patronage Refund no
longer ask to post on Compute: the computation opens for review, with what each member owes the cooperative, members
are removed one by one or together with the reason, then the batch is reviewed, approved and posted. One migration:
`database/migrations/2027_01_31_adjustment_passbook.sql` (`UPGRADE_v37.txt`).

## 14. Version 38: the additional requests for the Water + Coop systems (v9)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v9.xlsx` (three screenshots with notes on Sheet1) is implemented
in full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V9_CHECKLIST.md`. In short: on an
Interest on Share Capital or Patronage Refund batch, pointing at a member's basis (or tapping it on a phone) shows where
it comes from: the share capital balance stretch by stretch, the balance-days and their average, or the documents that
earned the patronage, then how the member's amount follows from it; the list of members has its totals (Basis,
Computed, Adjustment, Net) with the members removed and, while it is searched, the members shown; and a computation never
posted (in review, reviewed or approved) can be deleted, from the batch or from Distribution Batches, with the reason
kept in the audit trail. No migration (`UPGRADE_v38.txt`).

## 15. Version 39: the additional requests for the Water + Coop systems (v10)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v10.xlsx` (ten screenshots with notes on Sheet1) is implemented
in full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V10_CHECKLIST.md`. In short: for the
move from the former system, members, savings and share capital accounts, and time deposits are imported from CSV files
(Import Member, Import Savings, Import Time Deposit), each with a downloadable template and a review grid where every
row is checked, corrected in place or removed before the upload, which saves all rows or none; the accounts are made
Active and their balances entered with the savings transaction code chosen (INI Initial Savings Import, against Opening
Balance Equity, is added). Batch Deposit and Batch Withdrawal post a CSV file of account numbers and amounts through the
Savings Transaction Center; Import items brings in items of every type; Hold and Unhold earmark and release an amount
of a savings account; the GL Account box of a new savings transaction code opens; the Official Receipt offers every GL
account except those kept by the savings, time deposit, loan, receivable and inventory ledgers; the menus are renamed
(Financial, Members & Others) and put in the cooperative's order, with Member Disbursement (Cash Voucher) and
Cooperative Vouchers out of the menu. One migration, `2027_02_21_menus_imports_codes.sql` (`UPGRADE_v39.txt`).

## 16. Version 40: the additional requests for the Water + Coop systems (v11)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v11.xlsx` (two screenshots with notes on Sheet2) and the request
for a checker that came with it are implemented in full; every request is mapped to its code and its test in
`docs/ADDITIONAL_MODULE_V11_CHECKLIST.md`. In short: **Import Loans**, on the title bar of the Loan Accounts Center,
brings the loans of the former system in from a CSV file with the workbook's columns, choosing the balancing GL account.
Each loan is rebuilt from its release (its amortization schedule, the totals paid laid on the amortizations as paid on
their due dates), the past due interest of a matured loan and the overdue penalties are worked out unless the file gives
them, and the loans are reviewed before an all-or-none upload that makes them Active with their ledger and one journal
voucher per cut-off date and balancing account. Import Member has a second template with every other detail of the
member. On every upload review a row with a problem is shown in red, is checked again as it is corrected, and the red
rows can be removed at once. No migration (`UPGRADE_v40.txt`).

## 17. Version 41: the additional requests for the Water + Coop systems (v12)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v12.xlsx` (nine screenshots of Water Billing pages with notes on
Sheet3) is implemented in full; every request is mapped to its code and its test in
`docs/ADDITIONAL_MODULE_V12_CHECKLIST.md`. In short: the member search of the individual Bill Readings and of the
Statement of Account works again (every search had failed on a quoted result limit) and finds a member by any part of the
name, the account number or the street; each rate code has a Computation, Ladder Rate Billing (each tier's cubic meters at
its rate, added up: 13,230.50 for the workbook's 250 m3) or Straight Rate Billing (as before: 13,850.00), applied to every
water bill and to the reading preview; Issue Individual Charge bills several charge categories at once, each with its own
amount; Update Bill Record changes the charge category and the date issued of an uncollected bill by issuing it again
(the invoice replaced by "-R1"); the paid bill-code amounts of the official receipt are changed only with a new special
permission; the Collection Summary runs over a period of dates and times; Disconnection Management no longer slides under
the menu. One migration, `2027_03_07_water_ladder_billing.sql` (`UPGRADE_v41.txt`).

## 18. Version 42: the additional requests for the Water + Coop systems (v13)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v13.xlsx` (Sheet4, five screenshots with notes) is implemented in
full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V13_CHECKLIST.md`. In short: the
transaction history of the Inventory Center shows the balances after each movement in the order of the transaction dates,
so a back-dated transaction takes its place and no longer throws the balances off; **Water Billing → Billing → Fixed Share
Capital Billing** keeps each member's fixed share capital contribution (members with share capital only: the open share
capital account, frequency, start date, posting day and amount; Edit, Hold/Resume and Delete), posts the bills on their
day with no journal entry, and the water cashier collects them with the water bills: each collection is a deposit to the
share capital account by the savings transaction code chosen on the page (Dr cash, Cr share capital), a row of the
Savings Account Transaction ready for the passbook, on the receipt as FIXED SHARE CAPITAL and in the collection reports;
the Collection Summary has a Report type, Summary (as before, with a Share capital column) or Detailed (a column for each
code name collected). One migration, `2027_03_14_share_capital_billing.sql` (`UPGRADE_v42.txt`).

## 19. Version 43: the additional requests for the Water + Coop systems (v14)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v14.xlsx` (Sheet5, two screenshots with notes) is implemented in
full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V14_CHECKLIST.md`. In short: **Fixed
Share Capital Billing** has a **Term (days)** (the due date of each bill is its posting date plus the term; blank, the
bill has no due date, open), shown at the cashier with a Late mark once past; **Batch billing** puts several members
with their share capital accounts on fixed billing with the same amount, frequency, start date, posting day and term,
every one or none; **Import** takes the members from a CSV or Excel file (templates on the page) and shows every line
for review, in red with its problem when it has one, to correct in place or remove, before Post billing; **One-Time
Billing → Import Charges** does the same for many members' charges, each line with its own charge category and amount,
then issues one bill and one invoice per line as Issue Individual Charge does. One migration,
`2027_03_21_share_capital_terms_batch.sql` (`UPGRADE_v43.txt`).

## 20. Version 44: the additional requests for the Water + Coop systems (v15)

The workbook `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v15.xlsx` (Sheet6, six screenshots with two notes) is implemented
in full; every request is mapped to its code and its test in `docs/ADDITIONAL_MODULE_V15_CHECKLIST.md`. In short: a
**joint account** and an **institution** have the member form of the former program, **Joint/Institution Details**
(the membership name, the authorized representatives with their position or relation, the residence and office
addresses, the contact list) and **Membership Information** (the passbook number with **Get passbook number**, the
membership and PMES dates, the type, the status, the cluster and segmentation), with the status and type in large
letters; **Family and beneficiaries**, **Financial** and **Loan and savings grouping** are not shown for them. No
migration (`UPGRADE_v44.txt`); the sample database has a joint account and an institution.

## 21. Version 45: a correction of version 44

A water-service account with no first name (an organization of the former water program, or the account of a joint
account or an institution opened from Water Defaults) showed no name on Reading Entry and on other water lists, because
the lists joined the last name and the first name and the database returns no value when one part is missing; the
reading lists also showed the account's internal ID as its account number. Every water list now shows the last name
alone when there is no first name, and the account number where it says Acct (`UPGRADE_v45.txt`).

## 22. Version 46: the additional requests for the Water + Coop systems (v16)

The seven requests of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v16.xlsx` (`docs/ADDITIONAL_MODULE_V16_CHECKLIST.md`).
A joint account can be a **Regular - Joint** member, on the same form as Associate - Joint. The **address sub-groups**
are added, renamed, switched off and deleted beside every box that offers them and on Water Billing > Service &
Materials > Address Sub-groups. **Reading Entry** edits or deletes an unposted reading (with a reason in the audit log);
a posted reading stays locked. Every list box and search of **Water Billing** is **incremental** (from the first letter,
the names that start with it first, the keyboard). The **time deposit imbalance** of the workbook came from the
reconciliation: its subsidiary ledger of 2320 left out the accrued interest the members had withdrawn before maturity
(CAIW), which the journal entries had rightly debited to 2320; the reconciliation, the time deposit's Interest accruals
and the TD reports now deduct it. The water receipts print **Printed** or **Pre-Printed** (Company, Security & Closing
Date > Water Billing), on forms set up on **Receipt Layout Setup** as passbooks are (paper, margins, where each entry
prints, a test page). One migration (`UPGRADE_v46.txt`), for MySQL 5.5.

## 23. Version 47: the additional requests for the Water + Coop systems (v17)

The two requests of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v17.xlsx` (`docs/ADDITIONAL_MODULE_V17_CHECKLIST.md`).
**Billing Adjustments > Edit** opens the bill itself instead of the small Edit Uncollected Bill box: the bill as it is
printed (who it is billed to, its dates, its lines and totals; a water bill with its meter reading and tariff lines, an
installment bill with its schedule), its correctable fields as boxes on it, worked out again as they are typed with the
calculation the save uses, and saved with the class and a reason as before (the journal entry voided, a correction entry
-R1 posted). A due date before the bill date is now refused, and the term and the disconnection date follow a corrected
due date. **Generate SOA / Post Billing** (and Reports > Generate Statement of Account) has an **Individual Statement of
Account**: a member or customer chosen by name, account number or member number, every invoice of theirs still unpaid
whatever its billing period (water, one-time, installment amortizations, recurring, share capital), the ones ticked
printed on one statement with their balances, what is overdue and the total amount due. No migration (`UPGRADE_v47.txt`).

## 24. Version 48: a new company on the platform

**Platform > New company** failed for every company at its last step ("The new database does not match the program:
2026_12_01_water_billing.sql, 2027_01_24_account_types.sql"): the set-up (`app/Provision.php`) copied the template's
tables but not the water module's two views, the account types or the business units, which the water and account-type
upgrades had added since the platform was written. A new company now gets the views (from their definition in the water
migration, `WaterSchema::ensureViews`), the account types and business units, the cooperative's lists and the water
billing set-up of the template, links to what is not copied (sites, classes, items) cleared, the water institution
profile with its own details, and none of the template's registered name, CDA number and signatories. A template that
needs a program update is refused before anything is made. A failed company is set up again with **Set it up again**.
The New company page groups the copied lists, and the platform's top bar fits a phone. New test `tests/platform/run.sh`
(46 checks); every page of a new company opens without an error. No migration (`UPGRADE_v48.txt`).

## 25. Version 49: Data Import Management and the Technical prerequisites step removed

**Data Import Management** (Water Billing > Setup: the former water program's Account Master and Billing Master
files) is removed: its page, its eight server actions, its two helper libraries and its upload folder
`water/storage/imports`, the card on Water Settings, the registry entry (menu and page access), the starter's mapping
decisions and profile, and the copy of its lists to a new company. Page Access and User Role Configuration offer only
the pages the program has, so the page's row, which stays in the database, is not listed; a copy of its files left on
a server is refused for every user. Its guide (`docs/WATER_IMPORT_FILES.md`), test and results are removed; the import
history described in section 2 and in `docs/TEST_EVIDENCE.md` is that of the earlier versions. The **Technical
prerequisites** step of the set-up guide is removed (it blocked every business transaction while
`water/storage/imports` was missing or not writable); the guide has 7 required steps, from "Authorized administrator
available". The imports on the billing pages and the cooperative's imports are unchanged. No migration
(`UPGRADE_v49.txt`).

## 26. Version 50: an open billing period is not a step of the set-up guide

The **Billing readiness** step ("No open billing period exists for new readings") is removed from the water set-up
guide (`water/common/setupReadinessHelpers.php`): the guide has 6 required steps, and billing actions need those only.
Reading Entry says itself when no period is open and keeps Continue off; saving a reading (`wr_lock_open_period`) and
posting bills (`bp_assert_open`) refuse a period that is not open, as before. No migration (`UPGRADE_v50.txt`).

## 27. Version 51: Billing List on MySQL 8

**Billing List** failed on MySQL 8 with error 1525 "Incorrect DATE value: ''": its date filters, left empty, were
compared with the bill date as `(?='' OR bill_date>=?)`, which MySQL 8 refuses (MySQL 5.5 and MariaDB warn). An empty
or invalid date filter is now bound as NULL (`? IS NULL OR ...`). The suites were run on MySQL 8.0.46 with its default
settings as well as on MariaDB: the cooperative tests, the water end-to-end tests and a crawl of every page; a new
test scans every file for a date compared with a filter that can be empty. No migration (`UPGRADE_v51.txt`).

## 28. Version 52: the request of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v18.xlsx

One request: a **Price level** on the member's **Customer Defaults** (Member Center), to decide what the member pays
for the items. It is kept on the member's own customer record (`customers.price_level_id`, `app/MemberDefaults.php`,
`modules/coop/member.php`), so invoices, sales receipts, sales orders, estimates, statement charges, batch invoices and
the POS price the member's items by it, before the members' level of the line of business; water bills keep the price
of their bill codes. See `docs/ADDITIONAL_MODULE_V18_CHECKLIST.md`. No migration (`UPGRADE_v52.txt`).

## 29. Version 53: the accounting update (G-SMaRT Accounting versions 26 to 34)

The accounting side of the program brought up to G-SMaRT Accounting version 34: Ending Inventory - POS Cashier and the
date-and-time filters of the inventory movement reports (v26); item groups with a group price, a price variance account
and their own sales reports (v27); the card and e-wallet balances of Make Deposits with their details (v28); Sort by,
the comparative statements and the Report Center search (v29); the order of a day's stock and the Inventory Center
history (v30); the average cost on the books (v31); receipts ticked to settle and the menu name Financial (v32); Trial
Balance by Class and Statement of Cash Flows by Class (v33); journal entries to Undeposited Funds on Make Deposits (v34).

How it was merged: each accounting change was taken against the cooperative source the program grew from (accounting
version 25 plus the cooperative versions 26 and 27), hunk by hunk; an accounting hunk that would have removed a
cooperative change (lines of business, parties and the printed counterparty, locked posted documents, the
cooperative transaction types, the member and line-of-business price levels, the Excel export) was left out, and the
result was merged three ways into version 52. Where both sides changed the same thing they were joined: the cash flow
statements by class follow the program's account types (Financial > Account Types) and the inter-unit elimination;
the Trial Balance by Class's Total columns and the comparative income statements eliminate as the plain statements do;
the water collection report keeps its date-time boxes beside the accounting reports' time boxes; the Inventory Center
keeps the average after each line worked out in date order (now in the new day order); an item group's price follows
the member's price level; the no-cost check leaves out the documents the water module posts from its own records. The
accounting's six migrations are one script, `database/migrations/2027_04_04_accounting_update.sql` (safe to run
again, MySQL 5.5), registered in the update check and the installer; the two bundled databases were upgraded with it
and written again. The accounting's own upgrade notes are in `docs/accounting/`. See `UPGRADE_v53.txt`.

## 30. Version 54: workbook v19 (Loan Due on the water cashier page, the Member type filter, sales by member type)

The requests of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v19.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V19_CHECKLIST.md`:
Water Billing > Collections (Cashier) shows under the receivables a Loan Due panel for the member of the chosen
water-service account (Principal, Interest, Penalties and Total due as of the date of the transaction, each shown by
loan on hover or tap; display only, the loan payments stay on Teller > Loan Collection); Sales by Customer Detail, and
every report with a Customer type filter, has a Member type filter (All members, each member type, Non-members with the
walk-in sales); a new report, Sales by Customer Detail Group by Customer/Member Type, groups the sales by member type and
customer type with a subtotal per customer and per type. One migration, `2027_04_11_sales_by_member_type.sql` (the
report's page and access, MySQL 5.5), registered in the update check and the installer; both bundled databases written
again. See `UPGRADE_v54.txt`.

## 31. Version 55: workbook v20 (Upload Bill Balances)

The request of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v20.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V20_CHECKLIST.md`:
Water Billing > Billing > Upload Bill Balances uploads the unpaid balances of the members' and customers' bills of
Recurring Billing, Installment Billing, One-Time Billing and Fixed Share Capital Billing from a CSV or Excel file. The
file is one row per member with a balance column for each billing type (1, 2, 3 or 4 of them filled in), one row per
balance, or a mix; every balance is shown as a line of a review form before anything is recorded, a line with an error
in red with the reason, corrected in the form or deleted, and Record balances records every line or none. A recurring
balance becomes a recurring bill on the member's subscription (an ended subscription when the member is not enrolled), an
installment balance a contract paid in the installments left, a one-time balance a one-time bill, each with its invoice
(Dr A/R, Cr 39999 Legacy Water Balances Clearing), and a fixed share capital balance a share capital bill on the member's
fixed billing (no journal entry). The uploads are kept and listed with their lines; the same balance is not uploaded
twice. An Upload Balances button on the four billing pages and a card on Billing Management. One migration,
`2027_04_18_bill_balance_upload.sql` (two tables and the page with its access, MySQL 5.5), registered in the update
check and the installer, its tables added to the water base script; both bundled databases written again. See
`UPGRADE_v55.txt`.

## 32. Version 56: workbook v21 (Consolidated Import)

The request of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v21.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V21_CHECKLIST.md`:
Members & Others > Consolidated Import merges Import Members, Import Savings, Import Loans and Upload Bill Balances into
one file: once a member is imported, the member's savings and share capital accounts, loans, water-service account
(named by its account no., or opened from a rate code and a pipe size), fixed share capital billing and water bill
balances are imported with it. There is no fixed format: the columns are recognised by their names, the user may say
what any column holds (remembered for the next file), only the columns of what is imported are needed, and a member's
accounts may be on its row (numbered) or on the rows under it, any number of each; a member may have only savings,
savings and loans, or savings and bill balances. The file (CSV or Excel, up to 60,000 rows) is sent in pieces and read
into the database; every member, savings account, loan and bill balance is a line of a review form, a line with an
error in red with the cell and the reason in red, corrected in place (checked again at once) or removed and put back.
The checks are those of the four imports, the file as a whole, the water-service account and the fixed billing; saving
runs in steps, each member with its lines in one transaction, every line checked again first, and goes on where it
stopped. A Consolidated Import button on the Member Center, the three import pages and Upload Bill Balances. One
migration, `2027_04_25_consolidated_import.sql` (three tables and the page with its access, MySQL 5.5), registered in
the update check and the installer, its tables added to the base script; both bundled databases written again. See
`UPGRADE_v56.txt`.

## 33. Version 57: workbook v22 (Bill Accounts Center, the import of the chart of accounts, the water bill receipt on Letter paper)

The requests of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v22.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V22_CHECKLIST.md`.
Water Billing > Billing > Bill Accounts Center, laid out like the Loan Accounts Center, lists every bill of the members
and customers (posted water bills, one-time bills, each amortization of an installment, recurring bills and fixed share
capital bills, as the Individual Statement of Account and the cashier know them), one line per invoice with Account No.,
Name, Description, Bill Date, Invoice No., Due Date, Amount, Paid, Balance and Status; it opens on the open bills, and
the bill status shows the closed (fully paid) ones, the overdue ones, the ones not yet due, all or the cancelled ones.
Filters: bill code, zone, address sub-group, members or customers, bill type, bill dates, order; search as you type;
Excel and CSV exports and the printout (Save as PDF) of every bill found, a few thousand at a time; Collection,
Statement, Ledger and Account from a line. Financial > Chart of Accounts > Import reads a chart of accounts from a CSV
file or an Excel workbook (the chart's own Export read back unchanged) into the review form of the other imports: a
line with a problem in red with its reason and cell, corrected in place or removed, saved every account or none, the
main accounts first, the accounts already on the chart updated or left as they are, the rules of the account form. On
Member Information the address sub-group is renamed and added right in its box. The water bill / collection receipt
prints on Letter bond paper, portrait, the two copies one above the other, black, bold Courier New for the entries, with
no browser margins (so no header or footer); the pre-printed layout of Receipt Layout Setup is the same Letter sheet
by default in the new bold dot-matrix font, a layout saved as the former default read as the new one. One migration,
`2027_05_02_bill_accounts_center.sql` (the page and its access, no table, MySQL 5.5), registered in the update check
and the installer; both bundled databases written again. See `UPGRADE_v57.txt`.

## 34. Version 58: workbook v23 (the cut-off date of each row, time deposits in the Consolidated Import)

The requests of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v23.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V23_CHECKLIST.md`.
The workbook is the Consolidated Import template with a Cut-Off Date column the user added and two notes. The file's
Cut-Off Date column now dates the transactions of its row: the savings balances, the totals paid on the loans, the time
deposits and the bill balances. On the member's row it is the member's cut-off date, for every line of the member
without a date of its own (the rows under the member too); on a row under the member it dates that row; a line's own
date column comes first and the page's cut-off date last. The member line shows its date and each good line the date it
is entered on. Time deposits are a fifth kind of line in the same file, any number a member: principal, accrued
interest, date deposited, term, interest rate and maturity date (the term or the maturity date is enough), with the
product, certificate no., action at maturity, cut-off date and transaction code if given; checked as Import Time
Deposit checks them and saved Active with their certificate, their principal and accrued interest entered on their
cut-off date. The templates have the Cut-Off Date in the last column and a time deposit; Import time deposits has a
Consolidated Import button. No migration. See `UPGRADE_v58.txt`.

## 35. Version 59: workbook v24 (the name of a built-in account type)

The request of `ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v24.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V24_CHECKLIST.md`.
The workbook is a screenshot of Financial > Account Types > Fixed Asset with a note and an arrow onto its Name. The
name of a built-in account type is now written in on its page like the name of a type of your own; only the name
changes (what the type is, its accounts and their entries stay; it stays active and is not deleted), "Use the original
name" puts the original back, and the change is in the audit trail. The new name is shown wherever the type is: Account
Types, the Chart of Accounts and its export, the type pickers, Behaves as on a type of your own, the financial statements
(a renamed built-in type alone in its group heads the group: Property and Equipment in place of Fixed Assets), the
budgets and the messages. The original name stays the built-in type's own: no other type takes it, and the files to
import still read it. No migration. See `UPGRADE_v59.txt`.

## 36. Version 60: the accounting update (G-SMaRT Accounting versions 35 to 40)

The accounting side of the program brought up to G-SMaRT Accounting version 40, from `accounting-system (2).zip`, mapped
in `docs/ACCOUNTING_UPDATE_V40_CHECKLIST.md`: Disassemble / Process Items costed within 2% of its inputs and labor, and
the later inventory transactions costed again in date order after a back-dated, edited, voided or deleted processing
order, with their settings (v35, v36); the FB POS with its menu groups and item pictures (v35); a supplier on an expense
line, carried to its general ledger line (v36); "Add new" in the customer, supplier, name, account and item drop-downs,
and one New item button on the Inventory Center (v37, v38); POS Receipts with dates and times, a Cashier filter and
totals, an item group's price variance in the gross sales, the General Ledger's Cashier filter and the Cash Count Sheet
of a shift with its report on a quarter page (v38); Print and Save as PDF on every report (v39); files attached to
journal entries, checks, cash vouchers, bills, purchase orders, sales orders and invoices, kept in the database in
pieces of 256 KB and carried by the backups (v40).

As asked, only the accounting was taken: the links of the members to the invoices, sales receipts, cash vouchers, check
vouchers, journal entries and the other documents, and to water billing, are exactly as they were, and no new feature
adds a member anywhere (the expense line's supplier list leaves out a member's own supplier record; "Add new" adds
customers, suppliers, accounts and items, never a member). No water file changed.

How it was merged: the accounting's 46 changed program and manual files three ways (version 34 as the base, this
program, version 40); 28 merged by themselves and 18 were joined by hand keeping the cooperative and water changes; the
accounting's 12 new program files added and fitted to this program's lists, account types and register. The
accounting's three migrations are one script, `database/migrations/2027_05_09_accounting_update_v40.sql` (safe to run
again, MySQL 5.5), registered in the update check, the installer and the tests; the two bundled databases were upgraded
with it and written again. The accounting's own upgrade notes are in `docs/accounting/ACCOUNTING_UPGRADE_v35.txt` to
`v40.txt`. See `UPGRADE_v60.txt`.

## 37. Version 61: the water bill printed on the cooperative's pre-printed form (workbook v25)

`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v25.xlsx` asked for the Print Receipt of the collection receipt to fit the
cooperative's pre-printed water bill form (a scan of it was in the workbook), two copies of the same print (the
customer's and the company's), no header or footer, printed at once on an Epson LX-310, as the new default; the chat
added black text in a size and style a ribbon prints clearly, and that the sheet is 8.5 x 8 in with four forms, one
collection printing two side by side. Mapped in `docs/ADDITIONAL_MODULE_V25_CHECKLIST.md`.

The water bill now prints Pre-Printed by default on one row of the form, 8.5 x 4 in: the COWASSCO's copy on the left
and the Consumer's copy 4.18 in to its right, every entry in the box of the form made for it (measured on the scan),
in black Arial Bold of 8 to 12 points; a value too long for its box is narrowed to fit; the page has no browser
margins, so nothing but the entries prints. The form's charges box and the space under the amount in words have no
labels, so WATER FEE, ARREARS, CASH TENDERED and CHANGE print beside their amounts. The entries keep within the 8
inches the LX-310 prints across. Receipt Layout Setup has the new paper and the new font, and every entry can still be
moved there. "Print on plain paper" still prints the whole receipt on Letter paper. The members' links to the
documents and to water billing are unchanged.

One update script, `database/migrations/2027_05_16_water_bill_receipt_form.sql` (two company settings, run once):
Pre-Printed for the water bill, and a layout saved for Letter paper or the former 22 x 10 cm form put aside with a
copy kept. `UPGRADE_v61.txt` sets the LX-310 up (a Windows paper of 8.5 x 4 in, Tractor, High quality) and shows how
to print with no print window (kiosk printing). The bundled databases, both manuals and the water manual's Word and
PDF downloads were brought up to date.

## 38. Version 62: the water bill receipt prints Portrait

After version 61 the user's print window showed the receipt Landscape ("It is supposed to be Portrait on the
printer"). Version 61 gave the page the size of the form, 8.5 x 4 in, and a page wider than it is tall is printed
Landscape by the browser; naming "portrait" with it would turn the form's paper on its side and shrink the receipt. The
water bill page now has no size of its own, only no margins: it prints Portrait on the paper set on the printer, at
full size (one row of the form on the Epson LX-310's "Water bill form" of 8.5 x 4 in; along the top of a portrait
sheet on Letter paper), still with no header or footer. No database change. See `UPGRADE_v62.txt` and row 8 of
`docs/ADDITIONAL_MODULE_V25_CHECKLIST.md`.

## 39. Version 63: the water rate code and pipe size in the Consolidated Import templates

Asked: the Excel file of Members & Others > Consolidated Import is to include `water_rate_code` and `water_pipe_size`
(the user's request named the second `water_pip_size`; the column the import reads is `water_pipe_size`). The import
read both columns since version 56 (a water-service account opened for the member), but the templates did not show
them: the example member has a water account no., and an account on file and an account to open do not go on one
line. Both templates (Excel and CSV, both layouts) now have the two columns right after `water_account_no`; the second
example member opens a water-service account with the rate code and pipe size most water accounts have among those of
a complete tariff, written as the import reads them back (the rate code by its name when two share a code, the pipe
size by its name, which Excel does not make a date of). The Excel template formats the two columns as Text and lists,
on its Columns sheet, every rate code with what to write and its pipe sizes of a complete tariff. The template sent
back as it is checks with no line in red and, saved, opens the second member's account. The reading, checking and
saving of a file are unchanged (the rate code and pipe size lookups were moved into two methods the template shares).
No database change. See `UPGRADE_v63.txt`.


## 40. Version 64: the member's balances by product and by transaction, and the statements by class (workbook v26)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v26.xlsx`, one sheet of three screenshots with the requests beside
them; mapped request by request in `docs/ADDITIONAL_MODULE_V26_CHECKLIST.md`):
- Member Information: a summary balance of all the water bill codes of a member, and a drill-down on every balance of
  the member panel: water bills by bill code, then the invoices and payments; loans by loan code, then the release and
  payments; time deposits by product, then the deposits and accruals; savings by product or account number, then the
  deposits, interest and withdrawals; share capital by product, then the deposits, dividends and withdrawals.
- Member Master List: the water bills of each member with a water connection.
- A new report, Member Master List per Detailed Account: paid-up capital, savings deposits, time deposits and loans
  receivable per product, water bills per bill code, and the other receivables kept with a subsidiary ledger.
- Statement of Financial Condition, of Operations and of Changes in Equity by Class (Members & Others).

Built: a fifth balance on the member panel, Water bills (the open bills of the member's water-service accounts, every
bill code), shown for a member with a water-service account, on every page that shows the panel; each of the five
balances is a button that opens a window over the page with the balance by product, account, loan code or bill code
(level 1), and a line of it opens its transactions with the balance after each (level 2), printable, full screen on a
phone (`app/MemberBalances.php`, `modules/coop/_member_balances.php`, `assets/js/member_balances.js`; the views are
answered by Member Information, `drill=`, and follow its rights and the member's branch). The Member Master List has a
Water bills column (blank without a water-service account) whose amount opens those bills. The new report and the three
statements by class are in Members & Others > Reports, each right after the report it comes from; the statements by
class share the headings and the classification of the statements (moved into functions both use, the statements'
output unchanged), and their Total is the statement. One migration (four report pages and their rights, MySQL 5.5); the
manual (chapter 13) has the window and the four reports. See `UPGRADE_v64.txt`.

## 41. Version 65: import loan products (.xls, .xlsx, .csv) reviewed before the upload, and the delete of a loan product (workbook v27)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v27.xlsx`, one sheet: a screenshot of Loan Products with a box
"Import Loan Product" drawn beside New loan product, and five requests; mapped request by request in
`docs/ADDITIONAL_MODULE_V27_CHECKLIST.md`):
- a facility to import loan products, with its import format, from an .xls, .xlsx or .csv file;
- the loan products viewed in a form, for editing, before they are uploaded;
- a facility to delete wrong loan products not yet used for loan releases; a loan product with loan releases cannot be
  deleted.

Built: Import loan products on Loan Products (Create right), on the review grid of the other imports
(`app/CsvReview.php`): the Excel template (Import, Columns and Lists sheets) and the CSV template; a file of one row
per product with every detail of the product's page (`app/LoanProductImport.php`), read from a CSV file, an .xlsx
workbook or an Excel 97-2003 .xls workbook (a new pure-PHP reader of the compound document and its BIFF8 / BIFF5
records, `app/XlsReader.php`; also used by the chart of accounts import); every product shown in the grid with its
Details form in the parts of the product's page, checked with the rules of the page as you type, uploaded all or none.
Delete on Loan Products (Delete right), one product or several ticked, with the reason, only while no loan was released
with the product and no loan application names it (`app/LoanProducts.php`); the product goes with its charges, rates
and lines of the Loan Approval Matrix, and stays in the audit trail. The list has a Released column and is a card per
product on a phone. No migration. The manual (chapter 13, Loan Products) has the import and the delete. See
`UPGRADE_v65.txt`.

## 42. Version 66: Installment, One-Time and Fixed Share Capital Billing for the member under collection, on Collections (Cashier) (workbook v28)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v28.xlsx`; Sheet2 repeats the v27 requests, done in version 65; Sheet3:
two screenshots of Collections (Cashier) with three boxes drawn at the foot of the Receivables card, "Installment
Billing", "One-Time Billing" and "Fixed Share Capital Billing", pointing to "Receivables for ...", and one request;
mapped in `docs/ADDITIONAL_MODULE_V28_CHECKLIST.md`):
- a facility in the collection to add an Installment Billing, a One-Time Billing or a Fixed Share Capital Billing to the
  member under collection, to fast track the billing of unbilled transactions;
- the member's name filled in on the new billing; on saving, the collection form updated for the new bill; then the
  collection carried on.

Built: under the receivables, "Bill this member now" with the three billings, each to a user with the Create right of
its billing page. Each opens its form in a window over the collection form (`water/common/collection-billing.js`,
`.css`), the member under collection filled in and fixed, the date of the transaction and the class of the receipt
as the bill's; the options come from `water/process/getCollectionBillingOptions.php` (the bill codes, the account's
discount privileges, the member's share capital accounts and the billing an account is already on, the form token).
The save goes to the billing page's own endpoint (`addInstallmentBill.php`, `addOneTimeBill.php`,
`saveShareCapitalBilling.php`), which now answers a fetch call in JSON with the new bill (`business_json_reply`) and
its own form as before: the same checks, journal entries and audit trail. The receivables are then listed again with
the new bill marked New and ticked (`getAllReceivables.php` names each receivable's bill, contract or billing), what was
ticked before kept. The cashier's search also finds an account with nothing open yet, for a user who may bill it. No
migration. The water billing manual (2.8, in the Help Center and its Word and PDF downloads) has the procedure. See
`UPGRADE_v66.txt`.

## 43. Version 67: Imported Records, the savings, loans, time deposits and water bill balances of the imports corrected or deleted

Asked (6 December 2026; mapped in `docs/IMPORTED_RECORDS_V67_CHECKLIST.md`): a facility to edit or delete what the
imports brought, and only that: savings amounts while not printed on the passbook; loan amounts while not printed on the
passbook, the amortization schedule made again when the mode of payment or term is corrected, past due interest and
penalties added; time deposit amounts, member and term; water bill amounts and the member or customer.

Built: Members & Others > Imported Records (`modules/coop/imported_records.php`, `app/ImportedRecords.php`,
`assets/js/imported_records.js`), after Consolidated Import, with a button on every import page. The savings entries,
loans, time deposits and bill balances of Opening Balances Import, Import Savings, Import Loans, Import Time Deposits,
Upload Bill Balances and Consolidated Import are listed by kind with their import and whether they can still be
corrected; a window corrects or deletes one, with its reason (`import_corrections`, the audit trail). The import
voucher is never changed: a correction posts an adjusting cooperative journal voucher on the cut-off date of the import
(the member's account against the import's offset), which cannot be voided on its own (`CoopLedger::voidBlockers`). A
loan is made again by the import's own code (`LoanImport::writeLedger`, `CoopImport::openingLedger`, split out of the
imports unchanged), the loan as it will be shown as you type; past due interest and penalties are added in its ledger.
A water bill's invoice is voided and the corrected one ("-R1") posted against the Legacy Water Balances Clearing account.
One migration, `2027_05_30_imported_records.sql` (the table and the page with the rights of Consolidated Import, MySQL
5.5), registered in `app/Schema.php`, `tools/install.php` and the bundled databases. The User's Manual has the page (two
pictures), the water billing manual 2.9 the correction of an uploaded balance. See `UPGRADE_v67.txt`.

## 44. Version 68: Imported Records by import and by product; Teller > Water Bill Collection (workbook v29)

Asked (ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v29.xlsx; mapped in `docs/ADDITIONAL_MODULE_V29_CHECKLIST.md`): on
Imported Records, the water bills and the loans of the Consolidated Import displayed (another tab), with a filter by
bill code or bill name and by loan product, and a filter by savings product, loan product and bill code; the Collection
menu of Water Billing moved to Teller and named Water Bill Collection.

Built: each kind's list of Imported Records has a tab for each import that brought records of that kind, with how many
(All imports, Consolidated Import, the kind's own import page, Opening Balances Import; the import of each record worked
out in SQL exactly as the page names it), and a filter row: Savings product, Loan product, Time deposit product or Bill
code (with the bill's name, searchable by either, and the bills without one), Find and Show (`ImportedRecords::SOURCES`,
`filters`, `sourceCounts`, `productOptions`, `query`; `modules/coop/imported_records.php`). The product of each record
is shown plainly. The water cashier's pages (Collection Management, Collections (Cashier), Payment History,
Disconnection Management and the five pages opened from them) are Teller > Water Bill Collection, after Official
Receipt List and before the teller's reports (`WaterPages::MODULES`, `app/registry.php`, the water shell and the layout
opening and naming the section); keys, files, addresses and rights unchanged. One migration,
`2027_06_06_water_bill_collection_teller.sql` (the pages table, MySQL 5.5), registered in `app/Schema.php`,
`tools/install.php` and the bundled databases. The User's Manual has the filters and the Teller section (two pictures),
the water billing manual 3.0 the new place of the collection pages. See `UPGRADE_v68.txt`.

## 45. Version 69: Financial > Reporting; Imported Records printed, exported and a loan's schedule and ledger; Import Fixed Assets (workbook v30)

Asked (ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v30.xlsx; mapped in `docs/ADDITIONAL_MODULE_V30_CHECKLIST.md`): Report
Center, Memorized Reports and Saved Report Layouts moved from the Home menu to the Financial menu; View Amortization and
View Ledger on an imported loan; Print (a print preview with an option to save a PDF) and Export to Excel of the imported
records as the user filtered them, for savings, loans, water bills and time deposits; Import Fixed Assets on the Fixed
Asset Register, the assets viewed in a form for editing or deletion before they are uploaded.

Built: the three report pages are Financial > Reporting, the first section of the Financial menu (`app/registry.php`;
keys, files, addresses and rights unchanged). On Imported Records, Print and Export to Excel at the right of the tabs take
every record the tab and filters find (`ImportedRecords::sheet`, `allRows`, `total`, `showing`): a print preview with
Print, Save as PDF (`ReportPdf`) and Back, or an Excel workbook (`Xlsx`); they take the Print/Export right. An imported
loan's amortization schedule and loan ledger open in a window from its row and from the footer of the window that
corrects it (`a=loan_view`, the Loan Accounts Center's forms; back to the correction as it was left). Import Fixed
Assets reads a CSV file or an Excel workbook into the review form (`CsvReview`) and checks each asset as New asset would
(`app/AssetImport.php`): corrected, its details under Details, removed; uploaded every asset or none, with an opening
balance per asset or no entry, Run Depreciation going on after the depreciation of the former register. One migration,
`2027_06_13_report_tools_financial.sql` (the pages table, MySQL 5.5), registered in `app/Schema.php`,
`tools/install.php` and the bundled databases. The User's Manual has the Reporting section, the import of fixed assets,
and the printing, export and loan views of Imported Records (five pictures new or taken again). See `UPGRADE_v69.txt`.

## 46. Version 70: the Consolidated Import records a water account no. of the former system before its bill balances; no date of birth for joint and institutional members (workbook v31)

Asked (ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v31.xlsx; mapped in `docs/ADDITIONAL_MODULE_V31_CHECKLIST.md`): on the
importation file of the transition, the water account no. accepted first and recorded in the database, then the bill
balances posted to it, the file giving both the water account no. and the bill balances of that account; the same for
the savings, time deposits and loans, created by the file; no date of birth required for the member types Associate -
Joint, Regular - Joint and Associate - Institutional.

Built: the Consolidated Import accepts a water account no. that is not on file (`ConsolidatedImport::checkWater`,
`waterOpenFields`): its bill balances are checked against it, and saving records it first with the number of the file
for the member (`MemberDefaults::openWaterAccount`, `WaterAccounts::open` with a given number and no rate code), then the
savings, time deposits, loans and bill balances. Its rate code and pipe size are the row's, else the page's (two new
lists under Values for the blank cells), else none yet with a warning (Water Service Accounts sets them, many at once).
An account no. on file is as before; a rate code on its line is no longer refused. Member Information saves a member
whose account has no rate code yet. The savings, time deposits and loans were and are made with the numbers of the file;
the page and the manual say so. Import Members and the Consolidated Import take no date of birth for the joint and
institutional member types (`CsvImports::birthOptional`), the member saved with none and known by its name; the other
types still need it, and "Associate" alone names the three types it begins. The messages under a line of the review
stay in view when the lines scroll sideways. No migration. The User's Manual (chapter 13) has the new section on the
water account no. of the former system with a picture. See `UPGRADE_v70.txt`.

## 47. Version 71: an overpayment of interest and penalties accepted on importation; savings accounts opened for any member type with their balances; a blank time deposit rate filled in from the product (workbook v32)

Asked (ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v32.xlsx; mapped in `docs/ADDITIONAL_MODULE_V32_CHECKLIST.md`): accept the
overpayment of interest and penalties on importation, only the overpayment of the principal loan not allowed; on the
Consolidated Import, a savings account with no open account opened automatically and its balance accepted, for all
types of savings; a time deposit whose interest rate has no value filled in with the interest rate set up on the time
deposit product.

Built: Import Loans' rebuild of a loan (`LoanImport::rebuild`, used by the Consolidated Import and Imported Records)
accepts interest paid beyond the schedule and the past due interest, and penalties paid beyond those worked out: the
line is good with a note, and the loan is saved with no interest or penalty left, the overpayment kept on its ledger as
paid; the principal balance comes from the principal paid only, and a principal paid above the principal loan is still
refused. A savings or time deposit line whose product is not open to the member's type, or whose balance is outside the
product's maximum (or a time deposit's minimum) placement, is good with a note, and the account is opened for any
member type at saving (`Savings::open` and `TimeDeposits::place` for an import), in every import of balances; the
Savings Account Center and the counter keep the rules. A blank time deposit rate takes the product's rate for the
principal and term (`Savings::importRate`): in effect on the date deposited, else in effect today, else the first set up
to take effect later, else the product's one rate; the Consolidated Import shows it in a blue cell with a legend (also
the term worked out from the maturity date and a loan's rate from its product), Import Time Deposit fills the cell, and
Imported Records uses the same rate. No migration. The User's Manual (chapter 13) has a new section on the rates filled
in, the overpayments and the member types, with a picture. See `UPGRADE_v71.txt`.

## 48. Version 72: the Consolidated Import leaves out blank or zero bill balances, works out the billing type from the bill code (a water bill of the former system imported as an unpaid water bill), matches bill codes in any capitals and spacing, takes a blank time deposit term from the product, names the date deposited when there is no rate, and refuses lines dated after the cut-off

Asked (in the conversation of 8 December 2026; mapped in `docs/CONSOLIDATED_IMPORT_V72_CHECKLIST.md`): skip bill cells
that are blank or zero; work out the billing type from the bill code when the file doesn't give one (the water bill's
code means Post Billing); match bill code names without regard to capital letters or extra spaces; add the deposit date
to the time deposit "no interest rate" message; when the term is blank, use the product's term instead of counting the
days between the dates; reject lines dated after the cut-off. Asked of the user: what to do with a balance of the water
bill's code, which no import could make before; answered "Import as unpaid water bill". Asked in the conversation too:
allow interest paid above the computed and past due interest on the Consolidated Import; that is version 71, which the
server of the screenshot did not have yet.

Built: the bill balances of a row that are blank or zero make no line, counted on the review. A blank billing type is
worked out from the charge category (the water bill's code a Water Bill; with installments, Installment; a code an
active recurring plan bills, Recurring; else One-Time) and shown in a blue list cell with a note; the codes are matched
in any capitals and spacing (also in Upload Bill Balances). A Water Bill is saved as a posted water bill of the member's
water-service account, no reading, in a closed billing period of its own (FORMER-<bill date>), with its invoice against
the Legacy Water Balances Clearing account: collected at the cashier, listed on the Bill Accounts Center, the Statement
of Account, Upload Bill Balances' uploads and Imported Records (corrected, deleted); a FORMER period is never a previous
reading and never an overlap of a billing period. A blank time deposit term is the product's term, the rate looked up
for it, the maturity date given kept (a blank one from the term), in the Consolidated Import and Import Time Deposit;
the "no interest rate" message names the date deposited and the dates the rates take effect. A member's or a line's
cut-off date, or a bill date, after the cut-off date of the page is in red. No migration. The User's Manual (chapter 13)
has a new section on water bills, billing types and blank balances, with a picture. See `UPGRADE_v72.txt`.

## 49. Version 73: the Consolidated Import takes the former system's file as it is (file 10); Platform > Company copies the products and classes of another company

Asked (in the conversation of 8 December 2026, with `consolidated_import_rows_under_the_member_10.xlsx` and a screenshot
of the review on the company ByteMe, 12,820 lines in red; mapped in `docs/CONSOLIDATED_IMPORT_V73_CHECKLIST.md`): "What is
wrong with this?? Never ever change the excel, if u have something to change, its in the system to successfully import
this consolidated import rows". Asked of the user: where ByteMe's products come from, since a company the platform sets
up has none; answered "Copy from TEST 2".

Found: the file checked on a new company made as ByteMe is gives the same 12,820 lines in red: 8,417 for the products
ByteMe lacks, 3,752 for the member type "Associate", 568 for the bills of the second to fourteenth water accounts of 351
members (only the first account was read), 83 institutions with no first name, 8 lines dated after the page's cut-off,
8 second lines of one savings product, 1 member under two numbers; above the lines, no class (the file's Class column
was not read); and at saving, a member with no number could take the number of a member saved later.

Built: Platform > Company > Products and classes copies the classes, savings, share capital and time deposit products
(with their rates), loan charges and loan products (with their rates and charges) a company lacks from another company,
matching GL accounts and member types by code. The Consolidated Import says the products not set up once above the lines;
takes "Associate" as the individual type for a person and the institutional one for an institution; takes an institution
with no first name; imports two members of one name with two member nos. (a note); draws a member no. the file does not
use; reads the Class column (each line's journal entry under its row's class; a class not on Class List added on saving);
records each water account of a member and posts each bill to its own; makes a second water bill of an account on one
date another bill (FORMER-<date>-2); takes a line's own later cut-off date with a note; makes a second line of one savings
product a second account. With the products copied from a model of TEST 2, the whole file checks good and saves: 5,752
members, 7,752 savings accounts, 33 time deposits, 632 loans, 8,118 water bills on 3,535 water accounts, the trial
balance even. No migration. See `UPGRADE_v73.txt`.

## 50. Version 74: Member Center filtered per account with the Water Bill balance; Batch Member Edit; the Consolidated Import's Show only with problem; the water bills shown per bill date (workbook v33)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v33.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V33_CHECKLIST.md`): on the
Consolidated Import, "a facility that will show only the details of the data with problems" (a switch drawn beside the
tabs); on the Member Center, a filter by account (Share Capital, Savings, Time Deposit, Loans, Water Bill) and the Water
Bill balance of each member; a page Batch Member Edit under Member Center to edit member data by batch, with filters
(member type, address group, sex, per account, account class and others) and every field of the membership available to
choose for editing. Then, in the conversation of 8 December 2026: "in the consolidated import, please do not lump the
water bill per account, let the importation per Bill Date" and "the water bill should be displayed per bill date, do not
lump please".

Found: the Consolidated Import already saved each bill row as its own bill on its own bill date with its own invoice (file
10: 8,118 rows, 8,118 bills). What added the bills up was Member Information > Water bills: one line per bill code, the
bills of every account and date summed.

Built: Member Center's Per account filter and Water Bill column (the open balance of the bills of the member's
water-service accounts, the figure of the member's balances, one query a page, the amount opening the bills); Member
Information > Water bills one line per bill by bill date, a line opening that bill; the Consolidated Import's switch
Show only with problem (only the lines in red and only their problems, every tab counting its lines in red, the problems
listed once with their counts, names, numbers, dates and amounts written "...", a problem's lines alone); Members &
Others > Batch Member Edit (app/MemberBatch.php, modules/coop/member_batch.php, assets/js/member_batch.js): the filters,
the chooser of every detail of the membership by group, the grid saved all or none through Members::save (the name, its
parties, the TIN and mobile kept, the audit trail, the Water Defaults carried to the water-service account), Set for all
on the page or every member found in steps; a phone shows each member as a card. One migration (the page and its rights,
those of Member Information); the bundled databases rebuilt with it. See `UPGRADE_v74.txt`.

## 51. Version 75: the Water Account No. being paid on Collections (Cashier) (workbook v34)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v34.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V34_CHECKLIST.md`): on
Teller > Water Bill Collection > Collections (Cashier), "please display the "Water Account No." being paid", the label
"Water Account No.:" drawn after the member's name over the receivables.

Found: the page showed the member's name and the account ID only, and its search listed each water-service account by
name and ID; on file 10 a member with nine water-service accounts was nine lines of one name.

Built: the header of the receivables shows "Water Account No.:" and the account's number after the name (the account ID
kept at the right; "none" for an account with no number), also when the page opens on an account from a link, after a
payment and after a bill made at the cashier; the search lists each account with its Water Account No. (the search
endpoint returns it); the window of Bill this member now names the account by its Water Account No.; on a phone the
number is on its own line. The Water Billing manual updated. No migration. See `UPGRADE_v75.txt`.

## 52. Version 76: the user's Default Class, on every new transaction (workbook v35)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v35.xlsx`, mapped in `docs/ADDITIONAL_MODULE_V35_CHECKLIST.md`): a
"Default Class" in the user configuration (drawn under the inventory sites of User Accounts); every transaction the
user opens (Cash Voucher, Check Voucher, POS, Savings Transaction, Loan Collection, Loan Releases, Water Billing,
Journal Voucher and the others) starts on it, and the user can change it; with none, the system chooses no class.

Found: the POS already kept a default class per cashier (Settings > Point of Sale, `users.pos_default_class_id`), used
by the POS only; the required Class boxes of the cooperative and water forms started on the class the user chose last
in the session; the optional Class boxes of the accounting forms started blank.

Built: the Default Class box on the user's page (and New user), saved and audited, shown on the list of users; it is
the same value as the Default class of Settings > Point of Sale (no migration). `Classes::userDefault()` and
`Classes::startOn()`: every new transaction form starts its Class box on the Default Class (the required boxes of the
cooperative and water forms, the optional boxes of banking, journal, customers, vendors, inventory and fixed assets,
the POS, the Consolidated Import's class of the bill balances); a saved transaction keeps its class; a document made
from another keeps that one's class first; with no Default Class nothing is chosen (the last class of the session is no
longer taken). Settings > Point of Sale saves only the users on the page. The User's Manual (with new pictures of User
Accounts) and the Water Billing manual updated. See `UPGRADE_v76.txt`.

## 53. Version 77: the system as an app (PWA)

Asked: make the system installable as an app, with an icon on the phone or computer that opens it full screen without
the address bar; no Kotlin, no app store, no database changes. A manifest, a service worker that never keeps pages, an
offline page, the icons, the head tags, an Install app button in the top bar and an Install the app box on the log-in
page, the service worker registered on https or localhost only.

Built: `manifest.php` (the name from config/config.php through `app_name()`, the product name otherwise; the short
name `app_short_name()`; ./index.php, scope ./, standalone; theme #212529, the top bar, and background #f7f8fa, the
side menu; icons 192/512 any and maskable; no database or session, PHP output thrown away so the JSON stays valid);
`sw.js` (pages never stored, `offline.html` in their place with no connection; only styles, scripts, fonts and icons
under assets/ kept, older versions removed; non-GET requests, downloads and exports, other sites and other folders left
to the browser; cache names carry the folder); `offline.html`; `assets/icons/` (ICS on the brand blue);
`assets/js/pwa.js` (the browser's own install window when offered, otherwise the steps for the browser in use, with
"needs https or localhost" on other http addresses; hidden inside the installed app); `pwa_head()` in every page head,
the water pages through their shared frame. The top bars of the cooperative, water, platform and manual pages stay on
one row at every width. No migration. The User's Manual: Getting Started > Installing the system as an app. See
`UPGRADE_v77.txt`.

## 54. Version 78: the Previous Reading typed at most twice; Reading Entry on the cashier; Imported Records > Delete selected; why a member cannot be saved (workbook v35, second file)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v35.xlsx` of 10 December 2026, mapped in
`docs/ADDITIONAL_MODULE_V35_FILE2_CHECKLIST.md`): the Previous Reading typed for the migration from the former system,
at most twice an account, then locked; "Reading Entry" in Collections (Cashier) > Bill this member now, to type a
member's unrecorded reading and bill it; multiple delete of imported records (savings, share capital, time deposits,
loans, water bills). And the message of the same day: a message prompt naming the error when Add member or Add member
& New cannot save.

Found: the previous reading was read only, taken from the account's last reading on the server; a reading is billed by
Generate SOA / Post Billing once its period has ended; Imported Records deleted one record at a time; New member's
required Branch and Member type sit on the Membership tab, so with another tab shown the browser stopped the save
without a word.

Built: `bill_readings.prev_reading_typed` (migration `2027_06_27_typed_previous_reading.sql`) and the rule in
`wr_save_draft_reading` (a previous reading other than the last one counts as a time, two an account, refused after
that; the same unposted reading changed again is the same time), with the box, its note and Use the last reading on
Reading Entry, Batch Reading and the Edit window, and "typed" on the lists. `collectionReadingBill.php` and the
Reading Entry pane of the cashier's billing window: an open period that has ended, the reading typed, the bill worked out,
saved and posted in one transaction through the posting code now shared with Post Billing
(`waterReadingPostingHelpers.php`), listed New and ticked. Imported Records: boxes, the box of the page, Choose all
found, the bar, the window, deleted a few at a time (`ImportedRecords::deleteMany`, each as its own Delete) with the
ones not deleted listed. `SaveProblems` (app.js): the window of New member (and Member Information) with each problem,
its tab and box, Show; the server's refusal in it too; on other forms a required box on a hidden tab opens its tab.
The User's Manual (two sections, three pictures) and the Water Help Center (and its Word and PDF). See `UPGRADE_v78.txt`.

## 55. Version 79: loan releases deleted and left out of the report; Advance Interest; loan purposes; the Certificate of Time Deposit; member search; export of loans; Display Account Details (workbook v36)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v36.xlsx` of 10 December 2026, mapped in
`docs/ADDITIONAL_MODULE_V36_CHECKLIST.md`): a deleted or cancelled release left out of the Loan Releases report
(imported or released in the system); Delete of an erroneous release with no payment after it; loan purposes added and
edited; Advance Interest collected on release and applied to the amortizations as interest; the Certificate of Time
Deposit in the design of the picture; incremental searching of the member and the co-makers, and why only the A's were
listed as co-makers; Loan Release filtered by member name and loan product; Loan Accounts Center exported to Excel;
Member Center's Display Account Details (the kind chosen per product).

Found: the co-maker box (and the relatives', the representatives' and the vouchers' member boxes) held the first 400
members by name (2,000 accounts on the vouchers), which on 5,752 members ended in the A's; the member search took the
first 15 names beginning with the text; the report, the dashboard and the alerts counted cancelled loans; a release was
undone only by voiding its voucher; the purposes were fixed in the code.

Built: `LoanReleases` (the delete and its blockers) with Delete, its window, the filters and the phone cards of the
list; `LoanPurposes`, the page Loans > Setup > Loan Purposes and the New / Edit window of the application;
`loan_accounts.advance_interest` and `loan_products.advance_interest_terms` (migration
`2027_07_04_loans_advance_interest_purposes.sql`), the Advance Interest deduction (`Loans::advancePlan`), its posting as
a payment of interest on the release voucher and its place on the statements, the voucher lists and the reports;
`TdCertificate` (SVG, bundled OFL fonts, the coop mark); `Coop::searchMembers` by words with the marks and the remote
Combo (`coop_member_col`); the Export of Loan Accounts Center; `Members::accountBreakdown` and Display Account Details.
The User's Manual (sections, 15 pictures, the search index). See `UPGRADE_v79.txt`.

## 56. Version 80: installment invoices (workbook v37)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v37.xlsx` of 12 December 2026, mapped in
`docs/ADDITIONAL_MODULE_V37_CHECKLIST.md`): Customers > Create Installment Invoices, a type of invoice made separately,
"New Invoice - Installment"; Terms in months and a Mode of Payment, Monthly or Semi-Monthly; a facility to add or edit
the terms; the figures Amount, Less: Downpayment, Net Amount for Installment, Terms, Monthly Payment Due and View
Amortization; the downpayment connected to Receive Payments so that only the balance is put in installments; the logic
of loans without interest; an amortization schedule printed, exported to Excel or saved as PDF; the dues shown in
Receive Payments and at the Point of Sale; the A/R aging based on the schedule; an optional penalty on unpaid
amortizations.

Found: the Terms box of invoices and bills could only choose from the list; an invoice had one due date, so its whole
balance was aged from it.

Built: `Installments` (the schedule, the status of each amortization as of a date, the dues, the plan saved with its
downpayment, the aging pieces, the penalty), `installment_plans` and `installment_schedule`, `terms.installment_months`
with 3, 6, 12 and 24 Months, the numbering INS- and the page `cust.installments` (migration
`2027_07_11_installment_invoices.sql`); the invoice form in installment mode with the Installment card, its figures and
View Amortization (`assets/js/installments.js`); the downpayment received as a Customer Payment or applied from one
already received; the list, the Installment card of the saved invoice and the Amortization Schedule page with Print,
Excel and PDF; the dues in Receive Payments and the POS; the aging per amortization (`Aging::receivables`); the penalty
in Assess Finance Charges; `TermsList` and the Terms window (`assets/js/terms_pick.js`) beside the Terms box of
invoices, bills and installment invoices. The User's Manual (a new section, notes, 9 pictures, the search index). See
`UPGRADE_v80.txt`.

## 57. Version 81: editing an installment invoice: the Tax of an item group line, and the downpayment once its payment is deleted (workbook v38)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v38.xlsx` of 13 December 2026, mapped in
`docs/ADDITIONAL_MODULE_V38_CHECKLIST.md`): when the downpayment's payment of an installment invoice is deleted, the
downpayment should be editable and not locked; an installment invoice edited to Tax ZR (0%) was still saved with tax,
and its amortizations included the tax.

Found: the line was the item group GRP-WFH. A group line is saved as its items plus a price variance line, and each item
kept its own tax code (VAT12); only the variance took the Tax chosen on the line, while the form showed the line's Tax on
the whole group. The edit form showed the downpayment fixed whenever the plan had one, without looking at its payment,
and printed ", ." where the deleted payment's number had been.

Built: `ItemGroups::expand()` gives every item of a group and its variance the Tax of the group line (a line sent with no
Tax box keeps the group's own); `ItemGroups::mixedTax()` and `formMode()` open a group whose items are taxed differently
item by item on the edit form, with a note. `Installments::downState()` says whether the downpayment is paid by a payment
applied to the invoice, and why not; the form then offers Not received yet (chosen at first), Received now, From a payment
already received and No downpayment, with the amount; `savePlan()` keeps a paid downpayment and honours the choice
otherwise; `Txn::delete()` clears the link of a deleted customer payment. The invoice card and the schedule show an unpaid
downpayment. No database change. The User's Manual (a new part with two pictures, the Tax of a group line, the search
index). See `UPGRADE_v81.txt`.

## 58. Version 82: Open Loans and Closed Loans beside the title of the Loan Accounts Center (workbook v39)

Asked (`ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v39.xlsx` of 17 December 2026, mapped in
`docs/ADDITIONAL_MODULE_V39_CHECKLIST.md`): a filter beside the title of the Loan Accounts Center with Open Loans (not
yet fully paid loans) and Closed Loans (fully paid loans, whose ledger the user can still view).

Found: the page listed the open loans (current, past due, restructured); a fully paid loan was reachable only through
the toolbar's Filter > Status > Fully paid.

Built: "Filter:" with Open Loans and Closed Loans beside the title (a page may now put a control beside its title,
`title_after` of `layout_start()`; on a phone it sits under the title). Closed Loans is the fully paid loans,
`Loans::PAID_STATUSES` (paid, and renewed: paid off by a new loan), each with the date it closed. `la_status_where()`,
`la_scope_statuses()` and `la_scope()` in `modules/coop/_loan_ledgers.php` say which loans each Status lists and which
button it is under; the Status box of the Filter panel is grouped the same way (open, closed, other). The buttons set
the Status box, so the grid reloads as the search does and keeps the other filters (`assets/js/savings.js`). The
Ledger, Internal Ledger and View Schedule of a closed loan open from the toolbar as before; Collection stays greyed; the
loan's Loans button goes back to the Closed Loans. Print and Export to Excel follow the filter; the Excel file has a
Closed on column. No database change. The User's Manual (a new part with two pictures, the page's two pictures taken
again, the search index). One end-to-end check of version 55 that failed when the due date fell on the 29th to the 31st
now works the months out as the program does. See `UPGRADE_v82.txt`.
