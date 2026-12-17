# Cooperative module: automated test results

- Run: 2026-12-17 15:23:17 (Asia/Manila)
- Database: 8.0.46-0ubuntu0.24.04.6 (test database `coop_t82`, rebuilt from database/schema.sql + triggers + seed + the 2026_11_01, 2026_11_15, 2026_12_01 (water), 2026_12_20, 2026_12_27, 2027_01_03, 2027_01_10, 2027_01_17, 2027_01_24, 2027_01_31, 2027_02_21, 2027_03_07, 2027_03_14, 2027_03_21, 2027_03_28, 2027_04_04, 2027_04_11, 2027_04_18, 2027_04_25, 2027_05_02, 2027_05_09, 2027_05_16, 2027_05_23, 2027_05_30, 2027_06_06, 2027_06_13, 2027_06_20, 2027_06_27, 2027_07_04 and 2027_07_11 migrations)
- PHP 8.3.6, decimal engine: pure PHP
- Command: `php tests/coop/run.php --pure-php`
- Result: **298 passed, 0 failed** (5000 individual checks, 49.5s)

| # | Test | Result | Checks | ms |
|---|------|--------|--------|----|
| 1 | Decimal engine: exact sums, half-away-from-zero rounding, the reference ISC / PR figures | PASS | 17 | 22 |
| 2 | Amortization: equal amortization 20,000 at 18 % for 12 months gives 1,833.60 (reference workbook) | PASS | 12 | 0 |
| 3 | Amortization: fixed principal, straight add-on, lump sum and daily modes | PASS | 14 | 0 |
| 4 | Members: profile, duplicate check, status workflow, history and audit trail | PASS | 16 | 24 |
| 5 | Official receipt: share capital and savings in one receipt, one balanced voucher, shift totals | PASS | 19 | 38 |
| 6 | Savings withdrawal: available balance, minimum balance, supervisor approval for share capital | PASS | 18 | 139 |
| 7 | Teller shift close: cash count by denomination, shortage posted with supervisor approval | PASS | 8 | 72 |
| 8 | Check deposit: held until cleared, cleared to the bank, a returned check reverses it | PASS | 17 | 85 |
| 9 | Transfer between two members: one journal voucher, both subsidiary ledgers | PASS | 7 | 21 |
| 10 | Savings interest: average daily balance, rate tier, posting once, void restores the ledger | PASS | 20 | 138 |
| 11 | Dormancy: no member transaction for the product period, fee charged once per quarter, reactivated by a deposit | PASS | 6 | 44 |
| 12 | Time deposit: placement, rate by term, monthly accrual (once), maturity credited to savings | PASS | 22 | 70 |
| 13 | Time deposit: pre-termination at the reduced rate with the fee; renewal and its void | PASS | 15 | 116 |
| 14 | Loan application: eligibility checks, override with a reason, two-level approval by amount | PASS | 15 | 116 |
| 15 | Loan release: 100,000 less 3 % service fee and 5 % share capital = 92,000 net; one release only | PASS | 23 | 203 |
| 16 | Loan collection: penalty after the grace period, allocation penalty-interest-principal, the rest to the principal (version 35) | PASS | 21 | 120 |
| 17 | Loan payment void: schedule and balances rebuilt; payoff cancels the unearned interest | PASS | 17 | 65 |
| 18 | Loan interest accrual and penalty batch: once per date, cleared by the next collection | PASS | 14 | 143 |
| 19 | Waiver: requested by one user, approved by another; write-off and recovery | PASS | 13 | 45 |
| 20 | Loan renewal: the new loan pays off the old one, which is closed as renewed | PASS | 16 | 60 |
| 21 | Net surplus allocation: statutory funds, ISC and PR pools, posted once after the year end | PASS | 16 | 23 |
| 22 | Interest on share capital: average daily balance x rate, maker-checker, posted once, reversed by adjusting entry | PASS | 15 | 148 |
| 23 | Patronage refund: income earned from each member in the period, kept as payable, paid on a disbursement voucher | PASS | 6 | 45 |
| 24 | Branch isolation: a branch teller sees and touches only the members of the branch | PASS | 7 | 41 |
| 25 | Duplicate submission: one-time form token, unique numbers | PASS | 3 | 1 |
| 26 | Concurrency: two withdrawals at the same moment on one account, only the one the balance covers goes through | PASS | 4 | 1352 |
| 27 | Immutability: posted entries are voided with a reason, never deleted; the audit trail cannot be changed | PASS | 6 | 42 |
| 28 | Closed period: no member transaction on or before the closing date without the permission | PASS | 2 | 3 |
| 29 | Ledger integrity at the end: every voucher balances, subsidiary ledgers = control accounts | PASS | 12 | 4 |
| 30 | Batch deductions (payroll): savings and loan lines checked, nothing posted while a line has an error, one voucher | PASS | 18 | 126 |
| 31 | Passbook: printing starts on line 1, Start Line Skip leaves the fold blank, confirmed page by page, reprint and new passbook logged | PASS | 10 | 117 |
| 32 | Opening balances import: members, savings, time deposits and loans checked first, posted all or nothing, ledgers agree | PASS | 34 | 109 |
| 33 | Restructuring through an application: the loan paid off is left out of the limits; the new loan is flagged restructured | PASS | 15 | 164 |
| 34 | Disclosure statement: the effective interest rate discounts the amortizations back to the net proceeds | PASS | 5 | 0 |
| 35 | Regulatory figures: CAPR lines from the ledgers; the reconciliation catches a control-account entry made outside the member pages | PASS | 11 | 43 |
| 36 | Dashboard alerts: what needs attention is counted for the user who can act on it | PASS | 4 | 39 |
| 37 | Certificate of balances: each account on a past date from the ledgers; later postings are left out | PASS | 9 | 43 |
| 38 | Statement of Changes in Equity: the allocation moves the surplus to the funds; the ending total is the equity on the Statement of Financial Condition | PASS | 6 | 26 |
| 39 | Members who have left: paid out only as an approved settlement; only loan payments received; a deceased member is paid to the person named | PASS | 10 | 164 |
| 40 | Check deposits wait in the clearing account of their own code, and Check Clearing empties it | PASS | 12 | 86 |
| 41 | Loan set-up rules in effect: a charge applies from its effective date; products set to income when collected are not accrued | PASS | 4 | 11 |
| 42 | Ledger integrity after the additional cases | PASS | 9 | 2 |
| 43 | Party Master: a member, a customer and a supplier record of one person share one Party ID; nothing is linked by name alone | PASS | 24 | 15 |
| 44 | Acceptance scenario: the member buys on credit, pays, delivers goods, is paid by check, saves, borrows, repays and gets a patronage refund | PASS | 92 | 126 |
| 45 | Nonmembers: a nonmember customer and supplier, member and nonmember prices, members-only and approval rules, nothing in patronage | PASS | 24 | 41 |
| 46 | Two branches and lines of business: the party statement by branch, unit statements, inter-unit eliminations | PASS | 21 | 50 |
| 47 | Posted documents: locked against changes and deletion except by the permission with a reason; voids keep the document | PASS | 16 | 39 |
| 48 | Names on issued documents: an edited master does not change old documents; an authorized reissue corrects them with a reason | PASS | 14 | 16 |
| 49 | Roles and identity: revoke and restore keep history; linking duplicates needs the permission and moves records and documents; a wrong link is moved back | PASS | 28 | 38 |
| 50 | Permissions: confidential member details, page access of the new pages, lines of business switched off | PASS | 9 | 7 |
| 51 | Upgrade of data recorded before the Party Master: one party per record, never merged by name, crosswalk, snapshots, nothing posted changes, safe to run twice | PASS | 14 | 57 |
| 52 | Ledger integrity after the multipurpose cases: every document balances, every subsidiary ledger agrees with its control account | PASS | 21 | 10 |
| 53 | Water: one member is also a water customer (two service accounts) and a supplier; a nonmember neighbour has water only | PASS | 62 | 220 |
| 54 | Water: corrections keep their documents; a reversed receipt reopens the bill; a material issuance moves the one stock ledger | PASS | 32 | 53 |
| 55 | Class required: refused without one or with an inactive one; the voucher and every ledger line carry the class chosen | PASS | 9 | 24 |
| 56 | Journal entry changes: an explanation, a second user with the Approve right, the entry saved with the change; refused when the entry changed meanwhile | PASS | 20 | 35 |
| 57 | Member grouping lists: offered on the member form, renamed on the members that have them, not deleted while in use | PASS | 9 | 14 |
| 58 | Members on the name lists by their type, and on the customer lists | PASS | 8 | 12 |
| 59 | Water: a posting with a class carries it on the document and every line; a water form without a class is refused | PASS | 4 | 0 |
| 60 | Member defaults: every member has its own customer and supplier record, which follow the member and carry the Customer and Vendor Defaults | PASS | 20 | 35 |
| 61 | One name: the member is listed once on the name pickers; the entry is recorded on the record of the role the member plays | PASS | 30 | 32 |
| 62 | Member Water Defaults: the member form opens and keeps the member's water-service account; a disconnection date disconnects it | PASS | 29 | 41 |
| 63 | Savings Transaction Center: one transaction number series; the code decides the entry (User Account = the teller's cash, a GL account of its own); cash in the teller's shift | PASS | 25 | 39 |
| 64 | User profile cash account: a teller without a cash account of their own transacts with the cash account of their profile | PASS | 3 | 72 |
| 65 | Error correct: the erroneous transaction is negated in full (negative in its column), the entry reversed, never twice; a voided correction frees it again | PASS | 27 | 76 |
| 66 | Check deposits, memos, back entries and deletion: cheque details required; a memo takes the GL account chosen; a back entry needs a supervisor; a printed transaction is corrected, not deleted | PASS | 23 | 79 |
| 67 | R Check, close and delete account: a returned check is debited (clearing account, or the bank once cleared); closing pays the balance out with the closing code; only an unused account is deleted | PASS | 28 | 103 |
| 68 | Time deposit in the center and its accrued interest withdrawal (CAIW): numbered transactions; the interest paid comes out of the accrual, the principal stays; the settlement pays the rest; a void puts it back | PASS | 22 | 70 |
| 69 | Passbook: line numbers, the account name and number on every page, the fold left blank, a dash in the empty column, error corrections negative, and the print line reset | PASS | 11 | 103 |
| 70 | Loan Collection Form: the figures of the form (balances, dues as of the date, number of amortizations, last payment, payoff) and the open loans | PASS | 14 | 35 |
| 71 | Loan Collection Form: a check payment and its error correction (EC row negative, journal reversed, balances, schedule, status and last payment back, the cheques off the clearing account); the passbook, the validation and the list show both | PASS | 58 | 56 |
| 72 | Loan Collection Form: Error Correct of a cash payment pays it back from the drawer by a cash voucher; a payoff corrected opens the loan again (rebate undone, holds back); a receipt with other items and a cleared check are corrected another way; a bank payment by a journal voucher | PASS | 26 | 118 |
| 73 | Loan Collection Form: Override Payment applies the amount as entered (permission, must add up, within the balances); the list of collections by date range and search | PASS | 15 | 60 |
| 74 | Slip validation: margins (top, right, bottom, left), line spacing and font from Passbook Types; the former twips positions until they are set | PASS | 4 | 4 |
| 75 | Teller menu: Loan Collection and the Savings Transaction Center are under Teller (the page keys and the access stay); a switched-off line still closes them | PASS | 13 | 23 |
| 76 | Daily Collection & Disbursement Summary: every Loan Collection and Savings Transaction Center transaction of the teller, by source, error corrections taken back, net cash = the drawer | PASS | 21 | 273 |
| 77 | Loan Release Form: Cash release is a Cash Voucher of Banking from the cash account chosen, with the voucher ID, the class on every line and the deductions changed by the user | PASS | 33 | 87 |
| 78 | Cheque release: a check of Write Checks numbered with the cheque no., drawn on the bank account chosen; never edited or deleted, voided with the loan; a cheque no. used once | PASS | 23 | 188 |
| 79 | Loan release vouchers: the monitoring list has every voucher of a release (Banking and before), the approver and the preparer; the teller's cash comes from the drawer of the shift only | PASS | 13 | 136 |
| 80 | Internal Ledger: the additional interest and the penalty by the product set-up (missed amortizations, past maturity), the balances; the Loan Ledger Form in passbook view or every entry | PASS | 27 | 112 |
| 81 | Capacity to Pay: the entries saved on a loan application are where the borrower's next application starts; updated entries replace them, others stay | PASS | 9 | 38 |
| 82 | Credit Investigation: the borrower's last investigation is where the next one starts (residence, children, income, assets, references); an income without a source name is saved | PASS | 9 | 42 |
| 83 | Passbook lines as the former program: printing starts on line 1, Start Line Skip and No. of Line Skip leave the fold blank, after Max Lines line 1 of the next page with the header | PASS | 14 | 182 |
| 84 | Loan passbook: its own design, the header (Loan Type, Term, Due Date), the release on line 1, Release, Loan Payment, Loan Balance, Interest, Fines and Teller ID, an error correction negative | PASS | 16 | 180 |
| 85 | Passbook design: fields placed in tups from the Top / Left of their part, formats, condensed print; what is not of its kind is left out; the settings of before are carried; test pages | PASS | 18 | 14 |
| 86 | Delete a loan application: one never released goes with its co-makers, collateral, approvals, requirements and credit investigation; a released one stays | PASS | 16 | 115 |
| 87 | Payment allocation: nothing due, the whole payment goes to the principal; with dues, 1. penalties, 2. interest, 3. principal | PASS | 23 | 95 |
| 88 | Passbook run: unprinted lines on several pages print in one run, page by page (turn the passbook to page 2, 3 ...), and are marked printed together | PASS | 22 | 213 |
| 89 | Passbook run: the header modes of the design on the pages that follow (on a new page, with every printing, never) and a loan passbook over two pages | PASS | 7 | 255 |
| 90 | Account types: the fifteen built-in ones, types of your own behaving as one and linked to the Statement of Cash Flows; unique names; a built-in type keeps what it is | PASS | 14 | 6 |
| 91 | Giving accounts a type: the account keeps behaving as its built-in type for the modules; an account the modules post to keeps its base; a type in use keeps its base and is not deleted | PASS | 13 | 10 |
| 92 | Statements by account type: each type a classification (heading, accounts, total); a main account with its sub-accounts and their total; the summaries show main accounts only; the totals do not change | PASS | 29 | 34 |
| 93 | Statement of Cash Flows: each account type in its section; cash = the types counted as cash and cash equivalents; the statement ties to them whatever the sections | PASS | 10 | 24 |
| 94 | Main accounts on the statements: a sub-account of another built-in type follows its main account; the main account's own entries; a group of one built-in type has no type heading; depreciation stays an operating adjustment | PASS | 13 | 26 |
| 95 | Loan adjustment in the loan passbook: Print to Passbook prints it (code AJ, a decrease as a payment, an increase negative); the adjustments of before are passed over once | PASS | 14 | 103 |
| 96 | Loan Statement of Account: the search box lists the borrowers with outstanding loans (name, loan product, loan no.), narrowed by a name, a loan no. or a product | PASS | 17 | 102 |
| 97 | Interest on share capital and patronage refund: computed for review (nothing posted), the members who owe the cooperative stand out and are removed with the reason, then posted | PASS | 24 | 237 |
| 98 | Interest on share capital: the average daily balance shown day by day equals the basis of the batch, to the centavo | PASS | 17 | 97 |
| 99 | Patronage refund: the income earned shown document by document equals the basis of the batch | PASS | 6 | 36 |
| 100 | Delete a computation never posted: in review, reviewed or approved, with the reason and the rights; a posted batch is reversed instead | PASS | 20 | 613 |
| 101 | Import Member: every required field checked, the member type and dates as written in the file, the same member twice refused; uploaded all or none, Active | PASS | 14 | 78 |
| 102 | Import Savings: each account opened Active, its balance entered on the cut-off date with the savings transaction code chosen (one voucher per date and code against the code's GL account) | PASS | 16 | 29 |
| 103 | Import Time Deposit: each placement Active with its term, rate and maturity, its principal entered with the code chosen; the term in days, months or years | PASS | 10 | 26 |
| 104 | Batch Deposit and Batch Withdrawal: one transaction of the Savings Transaction Center per row (account no. and amount); the withdrawable balance, holds and restrictions checked; all or none | PASS | 14 | 45 |
| 105 | Hold and Unhold: an amount of the balance earmarked (at most what is withdrawable), the rest withdrawable; released one hold or every hold | PASS | 8 | 5 |
| 106 | Official receipt: every GL account as a fee or other item except those of the savings, time deposits, loans receivable and the receivables and inventory of sales | PASS | 18 | 15 |
| 107 | Menus: Financial and Members & Others in the cooperative's order; Member Disbursement and Cooperative Vouchers out of the menu (their vouchers still open) | PASS | 9 | 4 |
| 108 | Import Loans: the terms as a former system writes them (months or days, the mode, the amortization type, a rate a year or a month) | PASS | 4 | 1 |
| 109 | Import Loans: a diminishing loan rebuilt from its release (schedule, the totals paid on the due dates in order, the arrears), Active, one voucher against the balancing account | PASS | 15 | 45 |
| 110 | Import Loans: the overdue penalties worked out by the product's terms on the past-due amortizations, less the penalties paid; or as given | PASS | 6 | 31 |
| 111 | Import Loans: the past due interest of a matured loan, worked out on the principal unpaid from the maturity date at the loan's rate, less the interest paid beyond the schedule; or as given | PASS | 12 | 39 |
| 112 | Import Loans: what is refused (product, mode, type, rate, dates, amounts, the same loan twice, a fully paid loan, too much principal paid, the member, the closing date) | PASS | 14 | 35 |
| 113 | Import Member, the full template: every other detail of the member as a column the file may have; saved on the member and its lists | PASS | 14 | 24 |
| 114 | The checker of the reviews: a row's problems name its cells (by the column's name in the message, or as the check says), the answer to the page by line | PASS | 3 | 17 |
| 115 | Import Loans, after the review: the past due interest of a loan not yet matured in date order and collected first, the loan no. of the former system never drawn again, the accrued interest, a lump sum, the voucher by class and by cut-off date | PASS | 18 | 187 |
| 116 | Import Member, after the review: a column a problem names is shown so it can be filled in; the employer contact up to 40 characters | PASS | 2 | 4 |
| 117 | Ladder Rate Billing: the workbook's 250 m3 on RESIDENTIAL ASSOCIATE adds up each tier (13,230.50); Straight Rate Billing keeps 250 x 55.40 (13,850.00) | PASS | 5 | 0 |
| 118 | Ladder Rate Billing at the tier boundaries: the minimum charge, the first cubic meter of a tier, the last one | PASS | 8 | 0 |
| 119 | Ladder Rate Billing with the member discounts: the free cubic meters come off the top of the ladder, a percentage after them | PASS | 5 | 0 |
| 120 | Ladder Rate Billing set on a rate code: the bills of its accounts follow it (and go back when it is set back) | PASS | 3 | 55 |
| 121 | Bill Readings and the Statement of Account: the member search answers (each word in the name, the account number or the address) | PASS | 8 | 6 |
| 122 | Collection Summary over a period of dates and times: From and To carry a time; with times a receipt counts at the moment it was recorded, whole days by business date | PASS | 15 | 6 |
| 123 | Official receipt: the paid bill-code amounts are changed only by a user whose role has the permission (administrators always) | PASS | 4 | 1 |
| 124 | Migration 2027_03_07: the computation of the rate codes, Straight Rate Billing for those on file, safe to run again | PASS | 4 | 3 |
| 125 | Inventory Center history: a back-dated movement takes its place by date, and the balances after each movement follow the dates | PASS | 5 | 23 |
| 126 | Fixed Share Capital Billing: the posting dates (the posting day on or after the start date, every frequency after, the last day of a shorter month) | PASS | 9 | 0 |
| 127 | Fixed Share Capital Billing: only a member's open share capital account; one billing per account; the amount, frequency and day checked | PASS | 12 | 27 |
| 128 | Fixed Share Capital Billing: the bills are posted on their posting day with NO journal entry, once only, and the past days of a new billing at once | PASS | 9 | 37 |
| 129 | Fixed Share Capital Billing: hold stops the bills (the days on hold are not billed), resume starts again, an edit never bills a month twice, delete cancels the unpaid bills | PASS | 12 | 11 |
| 130 | Fixed Share Capital Billing at the water cashier: the bill is a receivable of the member's water account; the collection deposits to share capital by the code of the page (CSD), journal and passbook | PASS | 30 | 202 |
| 131 | Fixed Share Capital Billing: a receipt reversed (error correction) takes the deposit back with ECSD and its journal entry, and the bill is open again | PASS | 18 | 43 |
| 132 | Fixed Share Capital Billing guards: an edit never back-bills, a billing added again never bills a month twice, a closed account is not billed, the import codes are not offered | PASS | 9 | 53 |
| 133 | Fixed Share Capital Billing: the deposit of a water receipt is corrected only through the receipt; a pledged balance does not block it | PASS | 8 | 111 |
| 134 | Collection Summary: Summary shows the share capital beside the bills paid; Detailed a column for each code name collected, never put together | PASS | 14 | 10 |
| 135 | Migration 2027_03_14: the three tables, the receipt column and types, the page after One-Time Billing with its rights (run twice) | PASS | 13 | 26 |
| 136 | Term (days) of Fixed Share Capital Billing: the due date is the posting date plus the term; blank, the bill has no due date (open) | PASS | 8 | 37 |
| 137 | Batch Share Capital Billing: the members ticked get the same amount, frequency, start date, posting day and term, every one or none | PASS | 9 | 69 |
| 138 | Import of Batch Share Capital Billing: the lines checked (account, name, the form's values for blank cells, OPEN, a lost leading zero, duplicates), then posted every one or none | PASS | 19 | 56 |
| 139 | The Excel reader of the imports: text kept as typed (leading zeros), numbers as stored, a date cell as YYYY-MM-DD, the first worksheet | PASS | 4 | 2 |
| 140 | Import of One-Time Billing charges: each line its own charge category and amount, the price of the bill code for a blank amount, the water bill refused; one bill and invoice per line, every line or none | PASS | 19 | 59 |
| 141 | The review of an import refuses what posting would refuse: a date not in a known form, an amount too large, an account number a lost zero makes ambiguous, an account ID for an account that has a number, a bill code whose accounts cannot post, a class not chosen | PASS | 14 | 44 |
| 142 | The Excel reader: a worksheet written with a prefix (x:worksheet), rows of formatted empty cells left out, a cell far to the right not read, and "line N" of the review is row N of the worksheet | PASS | 3 | 39 |
| 143 | Migration 2027_03_21: the term and batch of a billing, the due date and term of a bill (run twice); every billing on file stays open | PASS | 11 | 26 |
| 144 | The joint account / institution form: its boxes are read in place of the individual's; the individual's own lists and the grouping are not read for it | PASS | 6 | 0 |
| 145 | A joint account and an institution saved with their representatives, addresses and contact list; saved again from the joint form, the details it has no box for are kept | PASS | 6 | 44 |
| 146 | Get passbook number: the next number of the Passbook series that no member has (a number given by hand is skipped) | PASS | 6 | 5 |
| 147 | Regular - Joint: a regular member type of the joint account form, beside Associate - Joint; the upgrade adds it once | PASS | 8 | 18 |
| 148 | Time deposit: the accrued interest a member withdrew before maturity (CAIW) is deducted from the accrued interest; SL = GL on the reconciliation and the reports | PASS | 17 | 127 |
| 149 | Address sub-groups: added, renamed on every member and water-service account that has it, switched off, deleted only when nothing has it | PASS | 13 | 22 |
| 150 | Reading Entry: an unposted reading is deleted with its reason (and can be read again); a posted reading, or one followed by a later reading, is refused | PASS | 11 | 81 |
| 151 | Incremental searching of the water-service accounts: every word typed is found; the names that start with what is typed come first | PASS | 3 | 10 |
| 152 | Pre-printed receipts: the layout is kept clean, saved and put back to the default; the entries are formatted and placed; the lines that do not fit are added together | PASS | 30 | 5 |
| 153 | Billing Adjustments > Edit: the bill itself; the preview works out what the save writes; a due date before the bill date is refused; the term and the disconnection date follow the due date | PASS | 17 | 125 |
| 154 | Individual Statement of Account: every unpaid invoice of the account whatever its billing period, dated on or before the statement date; partly paid by its balance, paid or deleted left out; found by name or account number | PASS | 19 | 149 |
| 155 | Version 49: the set-up guide has no Technical prerequisites or Import readiness step, and nothing depends on them | PASS | 64 | 24 |
| 156 | Version 49: Data Import Management is gone from the program; a leftover copy of its page or endpoints is refused | PASS | 27 | 1 |
| 157 | Version 50: no Billing readiness step; a reading or a posting still needs an open billing period | PASS | 15 | 21 |
| 158 | Version 51: no query compares a date with a filter that can be empty (MySQL 8 error 1525) | PASS | 2 | 46 |
| 159 | Version 52: a member's price level on Customer Defaults decides the price of the items the member buys | PASS | 19 | 50 |
| 160 | Version 53: the accounting update is installed; its migration runs twice without a change; the program asks for no other update | PASS | 24 | 37 |
| 161 | Version 53: an item group sold to a member: the member's price level on the group price and on its items, the variance to Item Group Price Variance, the group sales recorded | PASS | 26 | 93 |
| 162 | Version 53: an inventory part with no unit cost is not sold from a sales form; the bills the water module posts from its own records keep their rules | PASS | 6 | 37 |
| 163 | Version 53: the statements by class add up to the plain statements; the cash flow statements follow the account types and the comparative income statement the inter-unit elimination | PASS | 69 | 44 |
| 164 | Version 53: the report dates: a time after each date on the accounting reports, the date-time boxes of the water collection report unchanged | PASS | 10 | 6 |
| 165 | Version 53: the Inventory Center history: on one date the stock received before the stock sold; the balance and the average after each line in that order | PASS | 11 | 23 |
| 166 | Version 54: the Member type filter of Sales by Customer Detail: all members, one member type, the non-members (with the walk-in sales) | PASS | 23 | 63 |
| 167 | Version 54: Sales by Customer Detail Group by Customer/Member Type: members by member type, the others by customer type, a subtotal per customer and per type | PASS | 14 | 12 |
| 168 | Version 54: the loans due of a water-service account's member: principal, interest and penalty due by loan, as the Loan Collection form has them | PASS | 22 | 101 |
| 169 | Version 55: Upload Bill Balances reads either layout: one row per member with a column for each billing type (1, 2, 3 or 4 of them), or one row per balance | PASS | 12 | 70 |
| 170 | Version 55: Upload Bill Balances checks every line before anything is recorded (account, name, billing type, balance, dates, charge category, plans, installments, fixed billing) | PASS | 27 | 37 |
| 171 | Version 55: Upload Bill Balances records every line or none: a recurring bill, an installment contract, a one-time bill (each with its invoice, Dr A/R Cr clearing) and a share capital bill (no journal entry) | PASS | 38 | 97 |
| 172 | Version 55: Upload Bill Balances does not take the same balance twice: an earlier upload, the same bill date on a subscription or a fixed billing; a cancelled bill may be uploaded again | PASS | 12 | 37 |
| 173 | Version 55: migration 2027_04_18 adds the uploads, their lines and the page after Fixed Share Capital Billing with the rights of One-Time Billing (run twice) | PASS | 7 | 7 |
| 174 | Version 56: Consolidated Import knows the columns by their names (the four imports, other names, a second account numbered), and the user's choice is remembered | PASS | 12 | 21 |
| 175 | Version 56: Consolidated Import makes a line for each member, savings account, loan and bill balance: on one row or on the rows under the member, a member with only savings, savings and loans, savings and bill balances | PASS | 16 | 99 |
| 176 | Version 56: Consolidated Import checks every line with the checks of the four imports and the file as a whole; a value corrected in the review is checked again at once | PASS | 25 | 127 |
| 177 | Version 56: Consolidated Import saves the members with their savings, loans, water-service accounts, fixed share capital billings and bill balances, a few members at a time | PASS | 27 | 225 |
| 178 | Version 56: Consolidated Import saves thousands of rows: read in pieces, checked and saved in steps, each group of members in one transaction (a problem at saving keeps the members before it) | PASS | 10 | 13884 |
| 179 | Version 56: the migration 2027_04_25 adds the page (with the rights of Member Center) and the tables, and may be run twice | PASS | 5 | 6 |
| 180 | Version 57: the Bill Accounts Center shows every bill of the members and customers, the open ones by default, with Amount, Paid, Balance and the status of each | PASS | 17 | 106 |
| 181 | Version 57: the Bill Accounts Center filters by bill status, bill code, zone, address sub-group, members or customers, bill type, bill dates and the words searched | PASS | 19 | 21 |
| 182 | Version 57: the Bill Accounts Center is exported to Excel or CSV and printed with the lines found; it is a page of Water Billing > Billing given to the roles of the billing pages | PASS | 11 | 7 |
| 183 | Version 57: Chart of Accounts > Import reads the accounts of a file in its own words and shows the problems of each line before anything is saved | PASS | 13 | 2 |
| 184 | Version 57: Chart of Accounts > Import saves every account or none (main accounts first); an account on the chart is updated from its line or left as it is; the rules of the account form | PASS | 14 | 11 |
| 185 | Version 57: Chart of Accounts > Import reads the chart's own Export back unchanged, and an Excel workbook as a CSV file | PASS | 3 | 4 |
| 186 | Version 57: the water bill / collection receipt prints on Letter bond paper, portrait, two copies one above the other, black and bold, with no header or footer of the browser | PASS | 11 | 2 |
| 187 | Version 58: the Cut-Off Date column of the Consolidated Import file is recognised (as the user wrote it, and in other words); a line's own date column comes first | PASS | 4 | 0 |
| 188 | Version 58: the cut-off date of the member's row dates every line of the member without a date of its own; a row under the member dates its own lines; the page's date last; a wrong date in red on the member | PASS | 25 | 145 |
| 189 | Version 58: time deposits in the Consolidated Import (principal, accrued interest, date deposited, term, interest rate, maturity date), checked as Import Time Deposit checks them | PASS | 23 | 109 |
| 190 | Version 58: the time deposits of the Consolidated Import are saved Active with their certificate, rate and maturity date; the principal and the accrued interest entered on the cut-off date | PASS | 17 | 65 |
| 191 | Version 58: the templates of the Consolidated Import have the Cut-Off Date column and a time deposit; the Columns sheet explains them | PASS | 22 | 31 |
| 192 | Version 59: the name of a built-in account type is changed on its page; what it is stays; the audit trail; the name is checked; the original name comes back | PASS | 20 | 10 |
| 193 | Version 59: a renamed built-in type on the statements (the part that holds only it takes its name; with other types, a heading of its own), the totals the same | PASS | 29 | 53 |
| 194 | Version 59: the new name wherever the type is shown (the type pickers, what a type behaves as, the refusals, the reports); the files to import read the new name and the original one | PASS | 21 | 14 |
| 195 | Version 60: Disassemble / Process Items, the outputs must cost what the inputs and labor cost within 2% (a setting); the check is made on processing orders only | PASS | 14 | 45 |
| 196 | Version 60: a back-dated, edited, voided or deleted processing order has the later inventory transactions costed again in date order; the setting extends it to every inventory transaction or switches it off | PASS | 18 | 136 |
| 197 | Version 60: a supplier on an expense line (Customer / Supplier) goes to the general ledger line; the customers as on Customer:Job before, no member's supplier record added | PASS | 11 | 34 |
| 198 | Version 60: "Add new" in the drop-downs: customers, suppliers, accounts and items for those who may create them; the customer and name boxes of this system; an account box narrowed to its types; never a member | PASS | 12 | 14 |
| 199 | Version 60: the Cash Count Sheet of a shift, the General Ledger's Cashier filter, the price variance of an item group in the gross sales | PASS | 10 | 19 |
| 200 | Version 60: files attached to a transaction, kept in the database in pieces; program files refused; counted on the lists; in the backup as hex under 1 MB a statement; deleted with the transaction | PASS | 14 | 627 |
| 201 | Version 60: the FB POS lists, the update script runs twice, nothing pending | PASS | 9 | 23 |
| 202 | Version 61: the water bill prints Pre-Printed on the water bill form, one row of 8.5 x 4 in, the COWASSCO's copy on the left and the Consumer's on the right, every entry in the box of the form made for it | PASS | 19 | 0 |
| 203 | Version 61: black Arial Bold for a ribbon; an entry never prints past its Width (a longer value is condensed to it); no header or footer of the browser | PASS | 14 | 0 |
| 204 | Version 61: Pre-Printed is the Print Receipt of the water bill; its former defaults are read as the new one; a layout of the cooperative's own stays, told of the form | PASS | 8 | 4 |
| 205 | Version 61: the update script makes the water bill Pre-Printed and puts a Letter layout aside, once; run again it changes nothing | PASS | 8 | 37 |
| 206 | Version 63: the Consolidated Import templates have water_rate_code and water_pipe_size after water_account_no; the second example member opens a water-service account of a complete tariff | PASS | 19 | 12 |
| 207 | Version 63: the Excel template has the water columns formatted as Text, lists the rate codes and pipe sizes on the Columns sheet, and reads back as written | PASS | 20 | 26 |
| 208 | Version 63: the Excel template imported as it is checks with no line in red; saved, the second member's water-service account is opened with that rate code and pipe size | PASS | 7 | 168 |
| 209 | Version 63: with no complete tariff the template keeps the two columns, blank, and the Columns sheet says what to complete | PASS | 7 | 17 |
| 210 | Version 64: the member panel has a Water bills balance (every bill code of the member's water-service accounts) and each of its five balances opens by product, account, loan code or bill code | PASS | 30 | 162 |
| 211 | Version 64: a product opens its transactions: share capital deposits, dividends and withdrawals; savings deposits, interest and withdrawals; each with the balance after it | PASS | 12 | 2 |
| 212 | Version 64: a time deposit product opens each placement with its deposits and its accruals; a loan code its releases and payments | PASS | 14 | 6 |
| 213 | Version 64: a bill code opens its invoices and the payments applied to them, in date order with the balance | PASS | 12 | 8 |
| 214 | Version 64: the Member Master List has the water bills still owed by each member with a water connection, blank for the others | PASS | 8 | 50 |
| 215 | Version 64: Member Master List per Detailed Account: paid-up capital, savings, time deposits and loans per product, water bills per bill code and the other receivables with a subsidiary ledger | PASS | 18 | 63 |
| 216 | Version 64: the Statement of Financial Condition by Class: a column for each class, whose Total is the Statement of Financial Condition and whose classes add up to it | PASS | 7 | 22 |
| 217 | Version 64: the Statement of Operations and of Changes in Equity by Class: Totals of the statements, classes that add up, the equity of each class that of its Financial Condition | PASS | 15 | 34 |
| 218 | Version 64: the migration 2027_05_23 adds the four report pages after the reports they come from, with their rights, and can be run again | PASS | 22 | 30 |
| 219 | Version 65: the .xls reader reads Excel 97-2003 workbooks (xlwt, LibreOffice, shared strings over CONTINUE records, Excel 95) | PASS | 22 | 31 |
| 220 | Version 65: Import loan products, the check of each row (the rules of the product's page) | PASS | 30 | 11 |
| 221 | Version 65: Import loan products, the upload saves every product as reviewed, or none | PASS | 10 | 52 |
| 222 | Version 65: an .xls, an .xlsx and a CSV file of the same loan products give the same review | PASS | 6 | 12 |
| 223 | Version 65: Delete a loan product made by mistake; a product with loan releases is never deleted | PASS | 17 | 32 |
| 224 | Version 66: the cashier bills the member under collection by the Create right of each billing page | PASS | 5 | 6 |
| 225 | Version 66: the billing window lists the bill codes (not the water bill's) and the account under collection | PASS | 8 | 7 |
| 226 | Version 66: Fixed Share Capital Billing in the window: the member of the account, its open share capital accounts, the billing an account is already on | PASS | 7 | 24 |
| 227 | Version 66: the three save endpoints answer the cashier's window in JSON, the billing pages as before | PASS | 19 | 0 |
| 228 | Version 67: an imported savings balance is changed or deleted while it is not printed on the passbook; an adjusting voucher on the cut-off date keeps the ledgers in agreement | PASS | 33 | 116 |
| 229 | Version 67: a balance of Opening Balances Import (code OB) is corrected against the offset of that import; its time deposit too | PASS | 7 | 85 |
| 230 | Version 67: an imported time deposit: the principal, the accrued interest, the member and the term (and rate) corrected, then deleted; the general ledger by member follows | PASS | 17 | 91 |
| 231 | Version 67: an imported loan (Import Loans): its terms corrected make the schedule again, as the import makes it; the principal balance changed posts the difference; charges added are kept | PASS | 32 | 250 |
| 232 | Version 67: an opening loan balance (Opening Balances Import): the remaining term and mode corrected make the schedule again; the balance and the accrued interest corrected post the difference | PASS | 10 | 99 |
| 233 | Version 67: an uploaded water bill balance: the amount and the member or customer corrected (its invoice voided, the corrected one posted against the clearing account), or deleted; not once collected | PASS | 18 | 277 |
| 234 | Version 67: the page and its update script: after Consolidated Import, with its rights; the import pages and the record of each import named | PASS | 8 | 31 |
| 235 | Version 68: Imported Records shows what the Consolidated Import brought: each kind by its import (a tab for each), every record under the import that brought it | PASS | 53 | 1389 |
| 236 | Version 68: Imported Records filtered by product: the savings, loan and time deposit products, the bill code of a water bill (by its code or its name) | PASS | 51 | 2340 |
| 237 | Version 68: Teller > Water Bill Collection: the water cashier's pages moved from the Water Billing menu, their rights unchanged; the update script 2027_06_06 | PASS | 27 | 88 |
| 238 | Version 69: Report Center, Memorized Reports and Saved Report Layouts on the Financial menu (Reporting), their rights unchanged; the update script 2027_06_13 | PASS | 18 | 96 |
| 239 | Version 69: Imported Records printed and exported to Excel: every record the filters find (all the pages), in the order of the list, with its totals | PASS | 235 | 6092 |
| 240 | Version 69: an imported loan's amortization schedule and loan ledger (View Amortization, View Ledger), as the Loan Accounts Center shows them | PASS | 5 | 4 |
| 241 | Version 69: Import Fixed Assets: the file read for review, every row checked as the New asset page would (the category's life and method when blank), the problems in red with the cells they name | PASS | 30 | 24 |
| 242 | Version 69: Import Fixed Assets uploaded: every asset added to the register as the New asset page adds it, its opening balance posted (or none), every asset or none; Run Depreciation goes on after it | PASS | 18 | 102 |
| 243 | Version 69: Import Fixed Assets templates: the CSV and the Excel template (its columns and lists) read back for review without a problem | PASS | 7 | 19 |
| 244 | Version 70: a water account no. not on file is accepted by the Consolidated Import: recorded for its member with that number (with no rate code, or the row's), its bill balances good; an account no. on file as before | PASS | 17 | 258 |
| 245 | Version 70: saved, the water-service account of the former number is recorded first (the member's, no rate code or the row's), then its bill balances posted to it; the savings, time deposit and loan made with the numbers of the file | PASS | 19 | 437 |
| 246 | Version 70: the rate code and pipe size of the page (Values for the blank cells) for the accounts to record; a number taken refused | PASS | 12 | 160 |
| 247 | Version 70: Member Information saves a member whose water account has no rate code yet; choosing the rate code and pipe size sets them on the account | PASS | 5 | 5 |
| 248 | Version 70: Import Members takes no date of birth for Associate - Joint, Regular - Joint and Associate - Institutional (by code or name); the other types still need it; saved with none | PASS | 13 | 67 |
| 249 | Version 70: the Consolidated Import keys a joint member with no date of birth by its name; a member on file named again by that name gets its member no. asked | PASS | 3 | 34 |
| 250 | Version 71: Import Loans accepts an overpayment of interest (beyond the schedule and the past due interest) and of penalties; the principal paid may not be more than the principal loan | PASS | 23 | 125 |
| 251 | Version 71: the Consolidated Import takes a loan line with more interest paid than the schedule (picture 1); a loan or time deposit rate left blank shows filled in | PASS | 8 | 97 |
| 252 | Version 71: a savings account whose product is not open to the member's type is opened by the import and its balance accepted (picture 2), above the maximum balance too; the Savings Account Center still refuses it | PASS | 20 | 128 |
| 253 | Version 71: a time deposit with no interest rate takes the rate set up on its product, filled in (picture 3); taken for any member type and outside the minimum and maximum placement | PASS | 18 | 56 |
| 254 | Version 71: the Consolidated Import fills the blank time deposit rate with the product's (picture 3), the term from the maturity date; shown in the cell, typed over, saved | PASS | 12 | 90 |
| 255 | Version 72: a bill balance cell that is blank or zero makes no line of the Consolidated Import (either layout); the review says how many were left out | PASS | 6 | 33 |
| 256 | Version 72: a blank billing type is worked out from the bill code (the water bill's code is a Water Bill of Post Billing; a recurring plan's code Recurring; with installments, Installment; else One-Time), shown filled in; the codes matched in any capitals and spacing | PASS | 28 | 262 |
| 257 | Version 72: a water bill of the former system is never a previous reading; a billing period of this program may cover its date; the same water bill is not imported twice; an account's unpaid water bills on file are noted | PASS | 17 | 158 |
| 258 | Version 72: a blank time deposit term is the product's term (not the days between the dates), the rate looked up for it; the "no interest rate" message names the date deposited | PASS | 13 | 82 |
| 259 | Version 72 (version 73): a line with a cut-off date of its own later than the page's is taken, with a note (the member's, a balance's, a loan's, a time deposit's); a bill dated after the cut-off is refused | PASS | 11 | 98 |
| 260 | Version 73: "Associate" is Associate - Individual for a person and Associate - Institutional for an institution (no first name, saved as an institution); Import Members still asks | PASS | 7 | 88 |
| 261 | Version 73: two members of one name and date of birth, each with a member no. of the former system, are both imported; a member without a member no. gets a number the file does not use | PASS | 6 | 94 |
| 262 | Version 73: the Class column: each line's journal entry carries its row's class (or the member row's); a class not on Class List is added on saving; no class needed on the page | PASS | 8 | 111 |
| 263 | Version 73: a member with several water accounts (the rows under the member naming another account no.): each recorded, each bill posted to its own account; a bill of an account not the member's is in red | PASS | 9 | 162 |
| 264 | Version 73: a member's second line of one savings product is a second account; the products the file names that are not set up are said once above the lines | PASS | 6 | 79 |
| 265 | Version 74: Member Center filters the members per account (share capital, savings, time deposit, loans, water bill) and shows the balance of their water bills, one row per bill date on the member | PASS | 22 | 210 |
| 266 | Version 74: Consolidated Import, Show only with problem: the lines in red grouped by problem (names, numbers, dates and amounts left out), a problem's lines alone | PASS | 14 | 34 |
| 267 | Version 74: Batch Member Edit: every detail of the membership can be chosen; the filters (member type, sex, per account, account class, address sub-group ...) find the members; a value is checked as the member form checks it | PASS | 72 | 50 |
| 268 | Version 74: Batch Member Edit saves the grid all or none, each member as Member Information saves it (its name everywhere, its TIN and mobile kept, the audit trail) | PASS | 19 | 71 |
| 269 | Version 74: Batch Member Edit gives one value to every member found, a step at a time; a member that cannot take it is left as it is; the Water Defaults go to the member's water-service account | PASS | 14 | 103 |
| 270 | Version 74: Batch Member Edit is a page of Members & Others under Member Center, given to the roles of Member Information; the confidential details and the Water Defaults only for the users who may see and change them | PASS | 16 | 60 |
| 271 | Version 76: the user's Default Class: every new transaction form starts on it (optional and required Class boxes, the water forms, the POS), a saved one keeps its own; none set, no class is chosen | PASS | 24 | 7 |
| 272 | Version 76: Settings > Point of Sale keeps the Default Class of the users it is saved for, and leaves the others alone; the Consolidated Import starts the class of the bill balances on it | PASS | 7 | 11 |
| 273 | Version 78: the Previous Reading typed for the migration from the former system, at most twice an account; then locked to the last reading | PASS | 26 | 171 |
| 274 | Version 78: a reading posted at once as the water bill (Collections > Reading Entry), as Generate SOA / Post Billing posts it: the period ended, the bill date, the due date, the invoice and its class | PASS | 19 | 79 |
| 275 | Version 78: Imported Records, Delete selected: many records of a kind deleted at once with one reason, each as its own Delete deletes it; the ones that cannot be are listed with why | PASS | 22 | 301 |
| 276 | Version 78: the update script 2027_06_27 (MySQL 5.5): the column added once, the readings on file not typed, nothing else changed; Schema knows it | PASS | 10 | 6 |
| 277 | Version 79: Advance Interest collected on the release, taken from the proceeds and applied to the interest of the first amortizations | PASS | 28 | 71 |
| 278 | Version 79: Advance Interest by the product (the first N amortizations), none, an amount typed, and its limits | PASS | 15 | 193 |
| 279 | Version 79: Loan Release > Delete: a release made in error deleted when nothing was recorded after it; refused otherwise | PASS | 16 | 117 |
| 280 | Version 79: Reports > Loan Releases leaves out a deleted or cancelled release (a voided voucher, an imported loan deleted) | PASS | 7 | 176 |
| 281 | Version 79: incremental member search (every word narrows, the names that begin with what is typed first; co-makers beyond the first 400) | PASS | 10 | 61 |
| 282 | Version 79: Loan Purposes added, renamed (on the applications too), switched off and deleted | PASS | 12 | 59 |
| 283 | Version 79: Member Center, Display Account Details: each product of the kind chosen per member, with the totals of every member found | PASS | 9 | 79 |
| 284 | Version 79: the Certificate of Time Deposit in the design of the workbook | PASS | 27 | 33 |
| 285 | Version 79: the update script (MySQL 5.5), run twice | PASS | 14 | 44 |
| 286 | Version 79.1: "Database update needed" only when an update is missing; a database that cannot be read or is incomplete is named as such and left alone | PASS | 8 | 83 |
| 287 | Version 80: the amortization schedule: equal amortizations (the last takes the centavos), monthly or semi-monthly, no interest; and what it refuses | PASS | 25 | 0 |
| 288 | Version 80: an installment invoice with its downpayment received now: the payment (Receive Payments) applied, the schedule, the dues, the books | PASS | 38 | 43 |
| 289 | Version 80: the downpayment from a payment already received; an edit keeps it and makes the schedule again; a void | PASS | 18 | 77 |
| 290 | Version 80: the A/R aging follows the schedule; Assess Finance Charges charges the penalty of the invoice on overdue amortizations | PASS | 18 | 22 |
| 291 | Version 80: the Terms box: terms in days and installment terms in months added and changed from the form, with the rights of the page | PASS | 15 | 10 |
| 292 | Version 80: the update script: run twice, the page with the rights of Create Invoices, the terms and the numbers | PASS | 8 | 21 |
| 293 | Version 81: the Tax of an item group line goes to every item of the group: ZR saves no tax, VAT12 taxes the whole group; no Tax box keeps the group's own | PASS | 19 | 86 |
| 294 | Version 81: a group whose items carry different taxes opens item by item on the form, so each keeps its own; the buttons choose | PASS | 8 | 0 |
| 295 | Version 81: the downpayment of an installment invoice is edited again once its payment is deleted; the tax edit makes the amortizations without the tax | PASS | 41 | 236 |
| 296 | Version 81: a legacy link to a payment deleted before version 81 reads as deleted | PASS | 2 | 17 |
| 297 | Version 82: a loan paid off at the counter is a Closed Loan with the date it closed; its Loan Ledger, Internal Ledger and schedule still open; a renewed loan too | PASS | 21 | 272 |
| 298 | Version 82: Loan Accounts Center: Open Loans are the loans not yet fully paid, Closed Loans the fully paid ones (paid, renewed); the Status box under each | PASS | 20 | 6 |
