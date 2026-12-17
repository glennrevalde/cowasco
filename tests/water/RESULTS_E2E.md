# Water module end-to-end acceptance tests (HTTP)

- **Run:** 2026-12-17 15:20:30 (17.8 s)
- **Server:** http://127.0.0.1:8097
- **Database:** coop_e2e82 (fresh install + the former water database migrated with tools/migrate_water.php)
- **Environment:** PHP 8.3.6, 10.11.14-MariaDB-0ubuntu0.24.04.1
- **Result:** 975 passed, 0 failed, 975 checks


## 0. Set-up: one login, one session, mapping checks before posting

| Check | Expected | Actual | Result |
|---|---|---|---|
| admin signs in on the one login page (and sets a new password) | yes | yes | PASS |
| a water page opens in the same session (no second login) | 200 | 200 | PASS |
| the water page shows the unified menu (Water Billing, Chart of Accounts, Customers) | yes | yes | PASS |
| no PHP error on the water dashboard | yes | yes | PASS |
| collection policy saved through its page (penalty income account) | 181 | 181 | PASS |
| report signatories saved through Institution Configuration | 2 | 2 | PASS |
| six active water-service accounts with a working tariff found | 6 | 6 | PASS |
| an open billing period that has ended exists (080126_083126) | yes | yes | PASS |

## 7.1 Meter reading, rate computation, bill, A/R, collection, official receipt, GL, party statement, reports

| Check | Expected | Actual | Result |
|---|---|---|---|
| reading saved for account 114842 (23 m3) | yes | yes | PASS |
| account 114842: amount computed by the page = the tariff (same formula as before) | 1,030.40 | 1,030.40 | PASS |
| reading saved for account 114843 (8 m3) | yes | yes | PASS |
| account 114843: amount computed by the page = the tariff (same formula as before) | 246.40 | 246.40 | PASS |
| reading saved for account 114849 (41 m3) | yes | yes | PASS |
| account 114849: amount computed by the page = the tariff (same formula as before) | 2,230.40 | 2,230.40 | PASS |
| reading saved for account 114850 (15 m3) | yes | yes | PASS |
| account 114850: amount computed by the page = the tariff (same formula as before) | 499.50 | 499.50 | PASS |
| reading saved for account 114851 (30 m3) | yes | yes | PASS |
| account 114851: amount computed by the page = the tariff (same formula as before) | 1,314.00 | 1,314.00 | PASS |
| reading saved for account 114852 (12 m3) | yes | yes | PASS |
| account 114852: amount computed by the page = the tariff (same formula as before) | 411.60 | 411.60 | PASS |
| draft readings post nothing to the ledger | 0 | 0 | PASS |
| Post Billing without a class is refused (the class is required) | yes | yes | PASS |
| ...and posts nothing | 0 | 0 | PASS |
| Post Billing posts the period | yes | yes | PASS |
| every ledger line of the water bills carries the class chosen on the posting | 0 | 0 | PASS |
| the posted bills keep their class | 0 | 0 | PASS |
| bills posted | 6 | 6 | PASS |
| bill of account 114842 has its accounting document (event WBILL-1) | yes | yes | PASS |
| account 114842: invoice total = water bill amount | 1,030.40 | 1,030.40 | PASS |
| account 114842: invoice number = the bill's own reference number | 1 | 1 | PASS |
| account 114842: invoice is A/R of the account holder's customer record | 10 | 10 | PASS |
| account 114842: customer record belongs to the account's party | 31 | 31 | PASS |
| account 114842: invoice balanced (debits = credits) | yes | yes | PASS |
| account 114842: invoice carries the Water Utility line of business | 3 | 3 | PASS |
| account 114842: A/R debit on the water A/R account | Accounts Receivable | Accounts Receivable | PASS |
| bill of account 114843 has its accounting document (event WBILL-2) | yes | yes | PASS |
| account 114843: invoice total = water bill amount | 246.40 | 246.40 | PASS |
| account 114843: invoice number = the bill's own reference number | 2 | 2 | PASS |
| account 114843: invoice is A/R of the account holder's customer record | 11 | 11 | PASS |
| account 114843: customer record belongs to the account's party | 32 | 32 | PASS |
| account 114843: invoice balanced (debits = credits) | yes | yes | PASS |
| account 114843: invoice carries the Water Utility line of business | 3 | 3 | PASS |
| account 114843: A/R debit on the water A/R account | Accounts Receivable | Accounts Receivable | PASS |
| bill of account 114849 has its accounting document (event WBILL-3) | yes | yes | PASS |
| account 114849: invoice total = water bill amount | 2,230.40 | 2,230.40 | PASS |
| account 114849: invoice number = the bill's own reference number | 3 | 3 | PASS |
| account 114849: invoice is A/R of the account holder's customer record | 12 | 12 | PASS |
| account 114849: customer record belongs to the account's party | 38 | 38 | PASS |
| account 114849: invoice balanced (debits = credits) | yes | yes | PASS |
| account 114849: invoice carries the Water Utility line of business | 3 | 3 | PASS |
| account 114849: A/R debit on the water A/R account | Accounts Receivable | Accounts Receivable | PASS |
| bill of account 114850 has its accounting document (event WBILL-4) | yes | yes | PASS |
| account 114850: invoice total = water bill amount | 499.50 | 499.50 | PASS |
| account 114850: invoice number = the bill's own reference number | 4 | 4 | PASS |
| account 114850: invoice is A/R of the account holder's customer record | 13 | 13 | PASS |
| account 114850: customer record belongs to the account's party | 39 | 39 | PASS |
| account 114850: invoice balanced (debits = credits) | yes | yes | PASS |
| account 114850: invoice carries the Water Utility line of business | 3 | 3 | PASS |
| account 114850: A/R debit on the water A/R account | Accounts Receivable | Accounts Receivable | PASS |
| bill of account 114851 has its accounting document (event WBILL-5) | yes | yes | PASS |
| account 114851: invoice total = water bill amount | 1,314.00 | 1,314.00 | PASS |
| account 114851: invoice number = the bill's own reference number | 5 | 5 | PASS |
| account 114851: invoice is A/R of the account holder's customer record | 14 | 14 | PASS |
| account 114851: customer record belongs to the account's party | 40 | 40 | PASS |
| account 114851: invoice balanced (debits = credits) | yes | yes | PASS |
| account 114851: invoice carries the Water Utility line of business | 3 | 3 | PASS |
| account 114851: A/R debit on the water A/R account | Accounts Receivable | Accounts Receivable | PASS |
| bill of account 114852 has its accounting document (event WBILL-6) | yes | yes | PASS |
| account 114852: invoice total = water bill amount | 411.60 | 411.60 | PASS |
| account 114852: invoice number = the bill's own reference number | 6 | 6 | PASS |
| account 114852: invoice is A/R of the account holder's customer record | 15 | 15 | PASS |
| account 114852: customer record belongs to the account's party | 41 | 41 | PASS |
| account 114852: invoice balanced (debits = credits) | yes | yes | PASS |
| account 114852: invoice carries the Water Utility line of business | 3 | 3 | PASS |
| account 114852: A/R debit on the water A/R account | Accounts Receivable | Accounts Receivable | PASS |
| posting the same period again is refused | yes | yes | PASS |
| ...and creates no second invoice | 6 | 6 | PASS |
| a collection without a class is refused | yes | yes | PASS |
| the receipt and its journal entry carry the class | [1,1] | [1,1] | PASS |
| partial collection of account A accepted, receipt issued | yes | yes | PASS |
| the receipt has one payment document in the ledger | yes | yes | PASS |
| payment number = official receipt number | COL-20261217-152013-B21C | COL-20261217-152013-B21C | PASS |
| payment amount | 515.20 | 515.20 | PASS |
| payment debits the cashier's cash account | 230 | 230 | PASS |
| invoice A open balance after the partial payment | 515.20 | 515.20 | PASS |
| water bill A amount_paid | 515.20 | 515.20 | PASS |
| receipt document balanced | yes | yes | PASS |
| retry of the same request returns the same receipt | COL-20261217-152013-B21C | COL-20261217-152013-B21C | PASS |
| retry is reported as a duplicate | yes | yes | PASS |
| retry posts no second payment | 1 | 1 | PASS |
| two simultaneous collections of the same balance: exactly one accepted | 1 | 1 | PASS |
| invoice A fully settled, not over-applied | 0.00 | 0.00 | PASS |
| water bill A is paid in full | 1,030.40 | 1,030.40 | PASS |
| collection of account B with a 25.00 penalty accepted | yes | yes | PASS |
| the penalty is a finance charge of the account, settled by the same receipt | yes | yes | PASS |
| penalty credited to the penalty income account | 181 | 181 | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |
| account 114842: water open balance = ledger open balance | 0.00 | 0.00 | PASS |
| account 114843: water open balance = ledger open balance | 0.00 | 0.00 | PASS |
| account 114849: water open balance = ledger open balance | 2,230.40 | 2,230.40 | PASS |
| Consolidated Party Statement of account A opens | 200 | 200 | PASS |
| ...lists the water invoice number | yes | yes | PASS |
| ...lists the official receipt number | yes | yes | PASS |
| the printable official receipt opens with its number | yes | yes | PASS |
| ...issued in the cooperative's own name (company settings), not a hard-coded one | yes | yes | PASS |
| Party Center shows the water-service account of the party | yes | yes | PASS |
| report Trial Balance opens without an error | yes | yes | PASS |
| report General Ledger opens without an error | yes | yes | PASS |
| report Balance Sheet opens without an error | yes | yes | PASS |
| report Income Statement opens without an error | yes | yes | PASS |
| report Cash Flows opens without an error | yes | yes | PASS |
| report A/R Aging opens without an error | yes | yes | PASS |
| report Collection Summary opens without an error | yes | yes | PASS |
| report Revenue by Billing Period opens without an error | yes | yes | PASS |
| report Receivables by Source opens without an error | yes | yes | PASS |
| report Payment History opens without an error | yes | yes | PASS |
| report Water Service Account Statement opens without an error | yes | yes | PASS |
| report Water Posting Log opens without an error | yes | yes | PASS |
| report Account Mapping Validation opens without an error | yes | yes | PASS |
| report A/P Aging opens without an error | yes | yes | PASS |
| report Audit Trail opens without an error | yes | yes | PASS |
| Collection Summary shows today's receipt total | yes | yes | PASS |

## 7.4 Corrections: bill edit before collection, refusal after, collection reversal, re-collection

| Check | Expected | Actual | Result |
|---|---|---|---|
| the original invoice is voided (kept, marked void) | yes | yes | PASS |
| a revision invoice "-R1" is posted and linked to the original | yes | yes | PASS |
| revision total = the bill recomputed for 19 m3 | 632.70 | 632.70 | PASS |
| revision number shows the invoice number with -R1 | yes | yes | PASS |
| editing a collected bill is refused (no new revision) | yes | yes | PASS |
| reversed receipt: its payment document is voided, not deleted | yes | yes | PASS |
| the reversal is recorded with its reason and links to the receipt | yes | yes | PASS |
| invoice A open again by the reversed amount | 515.20 | 515.20 | PASS |
| water bill A amount_paid restored | 515.20 | 515.20 | PASS |
| reversing the same receipt twice changes nothing | 515.20 | 515.20 | PASS |
| the corrected collection is made with a new receipt number | yes | yes | PASS |
| invoice A settled again | 0.00 | 0.00 | PASS |
| trial balance after corrections: debits = credits | 0.00 | 0.00 | PASS |

## 7.1b One-time, installment and recurring bills; mapping exceptions block posting

| Check | Expected | Actual | Result |
|---|---|---|---|
| a bill code whose A/R account is not a receivable cannot post (legacy set-up exception) | 0 | 0 | PASS |
| ...and no one-time bill is left half-saved | 0 | 0 | PASS |
| bill code corrected on its page (A/R = Accounts Receivable - Water) | 274 | 274 | PASS |
| the one-time bill posts once the code is fixed | yes | yes | PASS |
| one-time bill invoice total | 50.00 | 50.00 | PASS |
| one-time bill credits the service fee income | 374 | 374 | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |
| installment contract posted as one invoice | yes | yes | PASS |
| installment invoice = contract total | 600.00 | 600.00 | PASS |
| three schedules | 3 | 3 | PASS |
| first installment collected | yes | yes | PASS |
| installment invoice open = contract less the first schedule | 400.00 | 400.00 | PASS |
| recurring plan created on its page | yes | yes | PASS |
| account F enrolled | 1 | 1 | PASS |
| the current-cycle recurring bill is generated and posted | yes | yes | PASS |
| generating again does not bill the same cycle twice | 1 | 1 | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## 7.3 Inventory: procurement, receipt, stock, issuance to the field, return, sale of a meter, valuation, A/P

| Check | Expected | Actual | Result |
|---|---|---|---|
| the inventory bill code WATER METER has its item in the one item master | yes | yes | PASS |
| a former water supplier is a supplier (vendor) of the cooperative with a party | yes | yes | PASS |
| purchase of 10 meters entered on Enter Bills | yes | yes | PASS |
| stock on hand +10 at the water site (one inventory ledger) | 10.00 | 10.00 | PASS |
| A/P: the supplier is owed 7,500.00 | 7,500.00 | 7,500.00 | PASS |
| 2 meters issued to the field: an inventory adjustment of the cooperative inventory | yes | yes | PASS |
| stock on hand after the issuance | 8.00 | 8.00 | PASS |
| issuance charged to the expense account at average cost (2 x 750) | 1,500.00 | 1,500.00 | PASS |
| issuance document balanced | yes | yes | PASS |
| reversal returns the stock | 10.00 | 10.00 | PASS |
| the issuance document is voided and kept | yes | yes | PASS |
| issued again with 1 meter | 9.00 | 9.00 | PASS |
| meter sold on a one-time bill and posted | yes | yes | PASS |
| stock on hand after the sale | 8.00 | 8.00 | PASS |
| cost of the meter sold (COGS 750.00) on the same invoice | 750.00 | 750.00 | PASS |
| stock valuation: 8 meters x 750.00 | 6,000.00 | 6,000.00 | PASS |
| inventory asset in the GL = stock valuation for the item | 6,000.00 | 6,000.00 | PASS |
| Inventory Valuation Summary opens and lists the meter | yes | yes | PASS |
| supplier paid on Pay Bills: the bill is settled | 0.00 | 0.00 | PASS |
| A/P owed to the supplier | 0.00 | 0.00 | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## 7.2b Opening a water-service account: party on file, duplicate check, no automatic membership

| Check | Expected | Actual | Result |
|---|---|---|---|
| the party search of the Open Account form finds the holder of account B | yes | yes | PASS |
| the second account is opened | 6889 | 6889 | PASS |
| ...on the party chosen (one party, two water-service accounts) | 31 | 31 | PASS |
| the party now holds two water-service accounts | 2 | 2 | PASS |
| the Party / Member Center lists both accounts on the water tab | yes | yes | PASS |
| a consumer who looks like a party on file is not given a second party silently (nothing saved) | 6889 | 6889 | PASS |
| ...the page says why and offers the party on file | yes | yes | PASS |
| with "This is a different person" the account opens | 6890 | 6890 | PASS |
| ...with a party of its own | yes | yes | PASS |
| opening water accounts makes nobody a cooperative member (members) | 0 | 0 | PASS |
| ...and writes nothing to the former membership register | 361 | 361 | PASS |
| the new parties are not members | yes | yes | PASS |

## 7.4b Permissions: a cashier collects, cannot post billing or open the ledger set-up

| Check | Expected | Actual | Result |
|---|---|---|---|
| cashier signs in | yes | yes | PASS |
| cashier opens Collections (Cashier) | yes | yes | PASS |
| cashier cannot open Post Billing (access denied page, 403) | yes | yes | PASS |
| ...and the denied page says so | yes | yes | PASS |
| cashier posting billing directly to the endpoint is refused (403) | 403 | 403 | PASS |
| cashier cannot open Make Journal Entries (403) | 403 | 403 | PASS |
| cashier collects account F | yes | yes | PASS |
| the receipt records the cashier who collected it | 16 | 16 | PASS |
| the payment document is attributed to the cashier | 16 | 16 | PASS |
| a request without the CSRF token is refused (403, code csrf_invalid; 419 is not an Apache status) | 403 | 403 | PASS |
| ...and says the form session expired | yes | yes | PASS |

## v41 Member search, Ladder Rate Billing, several charges on one form, a bill issued again, receipt amounts, a collection period with times

| Check | Expected | Actual | Result |
|---|---|---|---|
| Bill Readings: the member search finds the account by its first and last name | yes | yes | PASS |
| ...and by "last name, first name" | yes | yes | PASS |
| Statement of Account: the member search finds the account by its account number, and shows it | yes | yes | PASS |
| a name on no account finds nothing (an empty list, not an error) | yes | yes | PASS |
| a rate code on file keeps Straight Rate Billing after the upgrade | straight | straight | PASS |
| Rate Codes: the computation is saved as Ladder Rate Billing on its page | ladder | ladder | PASS |
| 45 m3 on Ladder Rate Billing = each tier's cubic meters at its rate, added up | 1,873.50 | 1,873.50 | PASS |
| ...below the Straight Rate Billing of the same 45 m3 (all of it at the rate of the tier it falls in) | yes | yes | PASS |
| the bill says how it was computed | Ladder Rate Billing | Ladder Rate Billing | PASS |
| the live preview of Bill Readings gets the computation of the rate code | yes | yes | PASS |
| ...and back to Straight Rate Billing: the same bill as before | 2,493.00 | 2,493.00 | PASS |
| two charges ticked on one form: two one-time bills | 3 | 3 | PASS |
| ...the typed amount of the first charge | 75.50 | 75.50 | PASS |
| ...the material at its sales price times the quantity (not the amount sent) | 1,200.00 | 1,200.00 | PASS |
| ...each with its own invoice | 2 | 2 | PASS |
| ...the stock of the material goes down by its quantity | 7.00 | 7.00 | PASS |
| ...and both carry the class chosen | 0 | 0 | PASS |
| no charge ticked: nothing is issued | 3 | 3 | PASS |
| the charge category of the bill changed | 5 | 5 | PASS |
| ...and its date issued | 2026-12-16 | 2026-12-16 | PASS |
| ...its amount follows the new category (a material at its sales price) | 1,200.00 | 1,200.00 | PASS |
| the first invoice is voided as replaced, not deleted | replaced | replaced | PASS |
| the corrected invoice -R1 is posted on the new date issued | yes | yes | PASS |
| ...crediting the income account of the new category | 44 | 44 | PASS |
| ...and the material leaves the stock | 6.00 | 6.00 | PASS |
| the re-issue is in the audit trail with the old and new values | yes | yes | PASS |
| a bill lowered from 100.00 to 80.00 gets a credit memo | yes | yes | PASS |
| ...then given another date issued: issued again for 80.00, the invoice and its credit memo replaced | yes | yes | PASS |
| ...the A/R of the bill is the 80.00 once | 80.00 | 80.00 | PASS |
| a negative amount is refused | 80.00 | 80.00 | PASS |
| the one-time bill of account E is collected | yes | yes | PASS |
| changing the category of a collected bill is refused | 2 | 2 | PASS |
| ...with the reason on the page | yes | yes | PASS |
| the administrator can change the receipt amounts before printing | yes | yes | PASS |
| a cashier without the permission sees them read-only | yes | yes | PASS |
| ...and can change them once the role is given the permission | yes | yes | PASS |
| Collection Summary: the whole day (00:00 to 23:59) lists every receipt of the day | 6 | 6 | PASS |
| ...the From and To fields take a date and time | yes | yes | PASS |
| ...a period ending before the first receipt's time lists none | 0 | 0 | PASS |
| ...a period starting at its minute lists them all again | 6 | 6 | PASS |
| ...and the receipts show their time | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## 7.5 Fixed Share Capital Billing: the member's fixed contribution, posted on its day with no journal entry, collected by the water cashier

| Check | Expected | Actual | Result |
|---|---|---|---|
| the member is the same party as water account C | 38 | 38 | PASS |
| Water Billing > Billing > Fixed Share Capital Billing opens | yes | yes | PASS |
| ...in the menu after One-Time Billing | yes | yes | PASS |
| ...with the transaction code upon collection (CSD) and the class | yes | yes | PASS |
| ...offering the member (an open share capital account) | yes | yes | PASS |
| the collection settings saved: CSD, the class | CSD/1 | CSD/1 | PASS |
| James Bond on fixed billing: monthly, 50.00, posting day 1 | yes | yes | PASS |
| the bills of last month and this month are posted at once | 2 | 2 | PASS |
| ...with NO journal entry | 29 | 29 | PASS |
| a second billing of the same account is refused | 1 | 1 | PASS |
| a stale form is refused (operation token) | active | active | PASS |
| Hold: the billing stops | on_hold | on_hold | PASS |
| Resume: active again, the next bill on the next posting day | yes | yes | PASS |
| the page follows the rights of the roles (a cashier without One-Time Billing) | yes | yes | PASS |
| the cashier finds account C with its share capital bills among the open items | yes | yes | PASS |
| ...two share capital bills listed at the cashier | 2 | 2 | PASS |
| the cashier collects the first bill (50.00, under the product's minimum deposit) | yes | yes | PASS |
| ...a CSD deposit on the Savings Account Transaction, the receipt as OR, waiting for the passbook | yes | yes | PASS |
| ...its journal entry: Dr the cashier's cash 50.00, Cr share capital 50.00, in the class of the page | [["11118","50.00","0.00",1],["3010","0.00","50.00",1]] | [["11118","50.00","0.00",1],["3010","0.00","50.00",1]] | PASS |
| ...the bill paid | paid | paid | PASS |
| the receipt prints FIXED SHARE CAPITAL 50.00 | yes | yes | PASS |
| Collection Summary (Summary): a Share capital column beside Bills paid | yes | yes | PASS |
| ...and the Report type drop-down (Summary, Detailed) | yes | yes | PASS |
| Collection Summary (Detailed): a column for each code name collected (WATER BILL, MEMBERSHIP FEE, FIXED SHARE CAPITAL) | yes | yes | PASS |
| ...the same total collected as the Summary | 2013.40 | 2013.40 | PASS |
| ...each receipt: its code names, penalty and compromise add up to its total (7 receipts, 3 code names) | 0 | 0 | PASS |
| Collection Corrections reverses the receipt of share capital only | yes | yes | PASS |
| ...ECSD takes the deposit back | ECSD/-50.00 | ECSD/-50.00 | PASS |
| ...the bill unpaid again | unpaid | unpaid | PASS |
| Delete: the billing deleted, its two unpaid bills cancelled | deleted/2 | deleted/2 | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## 7.6 Fixed Share Capital Billing: Term (days), Batch Share Capital Billing and its import; the import of One-Time Billing charges

| Check | Expected | Actual | Result |
|---|---|---|---|
| Add member with Term (days) 10: the bill of the 1st is due on the 11th | yes | yes | PASS |
| the cashier shows its due date | 2026-12-11 | 2026-12-11 | PASS |
| ...and collects it | yes | yes | PASS |
| the page offers Batch billing and Import, and the Term (days) field | yes | yes | PASS |
| Batch billing: both members on fixed billing, 25.00 monthly, term 5, one batch number | yes | yes | PASS |
| ...their bills of the 1st posted, due on the 6th | 2 | 2 | PASS |
| Import Batch Share Capital Billing opens (the rights of Fixed Share Capital Billing) | yes | yes | PASS |
| ...its CSV template (the columns and example lines) | yes | yes | PASS |
| ...and its Excel template | yes | yes | PASS |
| the file read for review: 3 lines, 2 with a problem (already on fixed billing; no such account), the leading zero lost in a spreadsheet found again | yes | yes | PASS |
| ...the lines in red removed: checked again, none with a problem | 0 | 0 | PASS |
| ...posting with a stale form is refused | yes | yes | PASS |
| ...posted: Rodman on fixed billing, 30.00 from the file, monthly from the form, no due date (OPEN), an import batch number | yes | yes | PASS |
| One-Time Billing offers Import Charges | yes | yes | PASS |
| Import One-Time Charges opens | yes | yes | PASS |
| the charges read for review: 5 lines, the water bill's code and a quantity above the stock in red | yes | yes | PASS |
| ...a blank amount takes the price of the bill code (MEMBERSHIP FEE 50.00), a material its price times the quantity | [75.25,50,1200] | [75.25,50,1200] | PASS |
| Issue bills: the three good lines issued | yes | yes | PASS |
| ...three one-time bills | 8 | 8 | PASS |
| ...each with its amount and due date (15 days, OPEN, 30 days) | yes | yes | PASS |
| ...each with its invoice on the ledger (balanced, for its amount) | 3 | 3 | PASS |
| ...the water meter out of stock (1) | 5.00 | 5.00 | PASS |
| ...posting the same review again is refused (the form was used) | yes | yes | PASS |
| no class chosen: said above the lines while checking, before anything is posted | yes | yes | PASS |
| a file larger than the server takes (8M) is said to be too large | yes | yes | PASS |
| the import pages follow the rights of their page (a cashier without One-Time Billing) | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## 7.7 Members: the joint account and institution form in the format of the former program

| Check | Expected | Actual | Result |
|---|---|---|---|
| New member > Joint account opens on Joint/Institution Details and Membership Information | yes | yes | PASS |
| ...Family and beneficiaries, Financial and Loan and savings grouping are not its tabs | yes | yes | PASS |
| ...NEW ASSOCIATE - JOINT, the membership name, the representatives, the addresses and the contact list | yes | yes | PASS |
| ...and Get passbook number (000001) | yes | yes | PASS |
| Add member: a joint account, an applicant, its name the membership name, Associate - Joint | yes | yes | PASS |
| ...its representatives with their relation | ["Lorna Garcia (Wife)","Ben Garcia (Husband)","Mia Garcia (Daughter)"] | ["Lorna Garcia (Wife)","Ben Garcia (Husband)","Mia Garcia (Daughter)"] | PASS |
| ...the joint boxes saved (the individual's ignored): address, office, contact list, passbook from the series, alert | ["","Luna Street","Market Road","09181112222","000001","Two representatives sign each withdrawal",0] | ["","Luna Street","Market Road","09181112222","000001","Two representatives sign each withdrawal",0] | PASS |
| ...opened again on its own form: Member ID, APPLICANT, ASSOCIATE - JOINT | yes | yes | PASS |
| ...a passbook number kept on a save; the representatives changed | ["000001",1] | ["000001",1] | PASS |
| a refused save (an e-mail that is not valid) shows the joint boxes as typed | yes | yes | PASS |
| an institution with a member type of individuals is refused | yes | yes | PASS |
| New member > Institution: NEW ASSOCIATE - INSTITUTIONAL | yes | yes | PASS |
| an individual keeps Personal, Family and beneficiaries, Financial, Membership and Loan and savings grouping | yes | yes | PASS |

## 7.8 Water-service accounts with no first name (organizations, joint accounts, institutions): their name and account number on every list

| Check | Expected | Actual | Result |
|---|---|---|---|
| the former water database has accounts with no first name (182), one with a working tariff: CIRCLE OF HOPE OUTREACH MINISTRY INC. | yes | yes | PASS |
| ...a reading saved for it | yes | yes | PASS |
| Reading Entry, Recorded Readings: the name and the account number (not "—" and the ID) | ["CIRCLE OF HOPE OUTREACH MINISTRY INC.","11038"] | ["CIRCLE OF HOPE OUTREACH MINISTRY INC.","11038"] | PASS |
| Reading History: found by its account number, with its name | yes | yes | PASS |
| Collections (Cashier) search: its name | yes | yes | PASS |

## v46 Reading Entry: an unposted reading edited or deleted; a posted one locked

| Check | Expected | Actual | Result |
|---|---|---|---|
| Recorded Readings: the unposted reading can be edited and deleted | yes | yes | PASS |
| ...a posted reading is locked, with the reason | yes | yes | PASS |
| Edit: the unposted reading is saved again with the new present reading | 15 | 15 | PASS |
| Delete without the security token is refused (403) | 403 | 403 | PASS |
| Delete needs a reason of at least 5 characters | yes | yes | PASS |
| a posted reading cannot be deleted | yes | yes | PASS |
| a cashier (no Delete right on Reading Entry) is refused (403) | 403 | 403 | PASS |
| Delete: the unposted reading is deleted | yes | yes | PASS |
| ...with its reason in the audit log | yes | yes | PASS |

## v46 Regular - Joint, address sub-groups, incremental searching, pre-printed receipts

| Check | Expected | Actual | Result |
|---|---|---|---|
| New member > Joint account: the Type list offers Regular - Joint beside Associate - Joint | yes | yes | PASS |
| water/views/address_subgroups.php opens | yes | yes | PASS |
| water/views/receipt_layouts.php opens | yes | yes | PASS |
| water/views/receipt_layouts.php?kind=official opens | yes | yes | PASS |
| Water Settings links the two new pages | yes | yes | PASS |
| Address sub-groups: the list | yes | yes | PASS |
| ...added | yes | yes | PASS |
| ...the same name again is refused | yes | yes | PASS |
| ...renamed, on the water-service account that has it | E2E Purok 8ee5f B | E2E Purok 8ee5f B | PASS |
| ...deleting it while an account has it is refused | yes | yes | PASS |
| ...deleted once nothing has it | yes | yes | PASS |
| ...a change without the security token is refused (403) | 403 | 403 | PASS |
| Member search: one letter is enough, the last names that start with it first | yes | yes | PASS |
| Receipt Layout Setup: the layout of the water bill is saved | yes | yes | PASS |
| ...its test page prints the layout with sample entries | yes | yes | PASS |
| the water bill / collection receipt on its pre-printed form: only the entries, two copies | yes | yes | PASS |
| the official receipt on its pre-printed form | yes | yes | PASS |
| ...put back to the default layout |  |  | PASS |

## v47 Billing Adjustments: Edit opens the bill itself; the Individual Statement of Account

| Check | Expected | Actual | Result |
|---|---|---|---|
| an unpaid one-time bill to correct (55.00, due in 5 days) | yes | yes | PASS |
| Billing Adjustments: Edit opens the bill (a link to the bill), the small Edit Uncollected Bill box is gone | yes | yes | PASS |
| the editor shows the bill itself: its kind and invoice number, billed to, the bill code, the amount, the totals | yes | yes | PASS |
| ...its correctable fields in the bill (the amount, the due date), the class and the reason beside it | yes | yes | PASS |
| the preview without the form token is refused (403) | yes | yes | PASS |
| preview: 65.50 due in 10 days, term 10 days, up by 10.50; the bill is not changed | yes | yes | PASS |
| preview: a due date before the bill date is refused, with the reason | yes | yes | PASS |
| preview of a collected water bill is refused (a debit or credit memo instead) | yes | yes | PASS |
| a refused correction (a reason too short) goes back to the bill with the message and the amount typed | yes | yes | PASS |
| ...and nothing is saved | 55.00 | 55.00 | PASS |
| the correction is saved from the bill: back on Billing Adjustments with the message | yes | yes | PASS |
| the bill: 65.50, due in 10 days, term (days) 10, corrected once | yes | yes | PASS |
| its invoice is replaced by the correction "-R1" for 65.50 | yes | yes | PASS |
| a water bill opens with its meter reading, consumption and the tariff lines | yes | yes | PASS |
| preview: 3 m3 more is priced at the tariff, as the save prices it | yes | yes | PASS |
| preview: a present reading below the previous one is refused | yes | yes | PASS |
| an installment bill opens with its payment schedule | yes | yes | PASS |
| preview: 601.00 spread again over the three due dates | 200.34, 200.33, 200.33 | 200.34, 200.33, 200.33 | PASS |
| a cashier cannot open the bill editor | yes | yes | PASS |
| ...nor ask for a corrected bill | yes | yes | PASS |
| trial balance after the corrections: debits = credits | 0.00 | 0.00 | PASS |
| a second billing period after the first (Bill Period Management) | yes | yes | PASS |
| the account has unpaid water bills in two billing periods | 2 | 2 | PASS |
| Generate SOA / Post Billing: the Individual Statement of Account tab | yes | yes | PASS |
| ...?tab=individual opens on it | yes | yes | PASS |
| ...and from Reports (Generate Statement of Account), beside the statement of one billing period | yes | yes | PASS |
| the member or customer is found by the account number, with the unpaid invoices counted | yes | yes | PASS |
| ...and by the last name | yes | yes | PASS |
| every unpaid water bill is offered, whatever its billing period | water:3,water:8 | water:3,water:8 | PASS |
| ...with the balances of the bills on file (water, one-time, installment, recurring) | 7,246.00 | 7,246.00 | PASS |
| account E: the corrected one-time bill (65.50) and every unpaid amortization of its installment contracts | yes | yes | PASS |
| a statement dated before the bills lists none of them | 0 | 0 | PASS |
| a statement date that is not a date is refused | yes | yes | PASS |
| the statement lists only the invoice chosen of the account; one not unpaid and another account's bill are left off and named | yes | yes | PASS |
| ...its total is that invoice's balance; the cooperative, the account and the General Manager are on it | yes | yes | PASS |
| a statement with no invoice chosen is refused | yes | yes | PASS |
| the statement of one billing period still lists that period's water bill | 1 | 1 | PASS |
| an installment amortization not yet due is listed but not ticked at first; the others are | yes | yes | PASS |
| a member or customer with two accounts is one name with both accounts | yes | yes | PASS |
| ...all accounts: the invoices of both, each with its account | yes | yes | PASS |
| ...no invoice twice (a share capital bill on the first account only) | 2 | 2 | PASS |
| ...one account: its invoices only | yes | yes | PASS |
| ...another person's account is refused | yes | yes | PASS |
| a recurring bill corrected with the same due date keeps its due date and term | yes | yes | PASS |
| ...a new due date: the term counts from the end of its service period | 20 | 20 | PASS |
| ...a due date before the end of the service period is refused | yes | yes | PASS |
| a cashier (no Post Billing) cannot read the statement data | yes | yes | PASS |

## v49 Data Import Management and the Technical prerequisites step removed

| Check | Expected | Actual | Result |
|---|---|---|---|
| the Data Import Management page is gone | 404 | 404 | PASS |
| ...and its endpoints | 404 | 404 | PASS |
| Water Settings: no Data Import Management card | yes | yes | PASS |
| Page Access does not offer Data Import Management (its row stays in the database) | yes | yes | PASS |
| the menu has no Data Import Management | yes | yes | PASS |
| the set-up guide: no Technical prerequisites step, the administrator first, 6 steps (no Billing readiness since v50) | yes | yes | PASS |
| ...and nothing in it about storage/imports | yes | yes | PASS |

## v50 An open billing period is not a step of the set-up guide

| Check | Expected | Actual | Result |
|---|---|---|---|
| the guide has no Billing readiness step | yes | yes | PASS |
| with no open period, the guide on Reading Entry is complete (nothing blocks the page) | yes | yes | PASS |
| Reading Entry says itself that no period is open | yes | yes | PASS |
| a reading for a period that is not open is refused | yes | yes | PASS |

## v51 Billing List with its date filters empty, set and not a date (MySQL 8 error 1525)

| Check | Expected | Actual | Result |
|---|---|---|---|
| date filters empty: the register loads | yes | yes | PASS |
| ...also sent empty by the Apply button | yes | yes | PASS |
| a date range with no bill: none listed, no error | yes | yes | PASS |
| a date range around every bill: all listed | yes | yes | PASS |
| a "date" that is not one is ignored, not an error | yes | yes | PASS |

## v52 Price level on the member's Customer Defaults (Member Center)

| Check | Expected | Actual | Result |
|---|---|---|---|
| the member's Customer Defaults tab has a Price level with the cooperative's levels | yes | yes | PASS |
| ...in the form the member is saved with | yes | yes | PASS |
| saved from the member form on the member's own customer record | 11 | 11 | PASS |
| ...with a line in the audit trail | yes | yes | PASS |
| an invoice, sales receipt or order for the member asks for the price at the member's level (15% off) | 33991.50 | 33991.50 | PASS |
| opened again: the level is shown chosen | yes | yes | PASS |
| cleared from the form: the member pays the members' level of the line of business, else the standard price | yes | yes | PASS |

## v53 The accounting update (G-SMaRT Accounting versions 26 to 34)

| Check | Expected | Actual | Result |
|---|---|---|---|
| the fourteen new reports open for the administrator | yes | yes | PASS |
| the Report Center: the search box, the Financial Reports card, and the cooperative and water cards still there | yes | yes | PASS |
| Statement of Cash Flows by Class: the sections follow the account types, and it ties | yes | yes | PASS |
| the water Collection Summary keeps its date-and-time boxes | yes | yes | PASS |
| Ending Inventory - POS Cashier: a date box and a time box each | yes | yes | PASS |
| Make Deposits: the card and e-wallet balances with their Details | yes | yes | PASS |
| ...the Details of Card Clearing open | yes | yes | PASS |
| Vendors: Receive Items List | yes | yes | PASS |
| Vendors: Receive Items and Enter Bills List | yes | yes | PASS |
| an item group sold to a member: the group price at the member's level (1,000.00 less 20%) | 800.00 | 800.00 | PASS |
| Company, Security & Closing Date: the item group and no-cost settings | yes | yes | PASS |

## v54 Loan Due on the water cashier page, the Member type filter, Sales by Customer Detail Group by Customer/Member Type

| Check | Expected | Actual | Result |
|---|---|---|---|
| the cashier page has the Loan Due panel (shown once an account is chosen) | yes | yes | PASS |
| the cashier gets the loans due of a member's water-service account | yes | yes | PASS |
| a date that is no date is today | 2026-12-17 | 2026-12-17 | PASS |
| a non-member's account: no member, no loans (the panel stays hidden) | yes | yes | PASS |
| not signed in: refused | yes | yes | PASS |
| Sales by Customer Detail: the Member type filter (All members, the member types, Non-members) | yes | yes | PASS |
| ...run for All members: named in the heading | yes | yes | PASS |
| Sales by Customer Detail Group by Customer/Member Type opens with its type groups | yes | yes | PASS |
| ...listed in the Report Center | yes | yes | PASS |

## v55 Upload Bill Balances: recurring, installment, one-time and fixed share capital balances from a file, reviewed before they are recorded

| Check | Expected | Actual | Result |
|---|---|---|---|
| Water Billing > Billing > Upload Bill Balances opens | yes | yes | PASS |
| ...in the Billing menu, after Fixed Share Capital Billing | yes | yes | PASS |
| recurring_bill: an Upload Balances button to the page | yes | yes | PASS |
| installment_bill: an Upload Balances button to the page | yes | yes | PASS |
| one_time_billing: an Upload Balances button to the page | yes | yes | PASS |
| share_capital_billing: an Upload Balances button to the page | yes | yes | PASS |
| the CSV templates: one row per member (a balance column for each billing type) and one row per balance (a Billing type column) | yes | yes | PASS |
| ...and the Excel templates | yes | yes | PASS |
| the file read for review: 6 rows of 1 or 2 balances make 8 lines, each with its row; 2 in red (share capital of a non-member, no such account) | yes | yes | PASS |
| ...each line with its billing type (the group added up on the page) | ["recurring","share_capital","installment","share_capital","one_time","share_capital","recurring","recurring"] | ["recurring","share_capital","installment","share_capital","one_time","share_capital","recurring","recurring"] | PASS |
| ...the cells a line does not use (an installment uses the installments and the payment mode) | ["share_capital_account"] | ["share_capital_account"] | PASS |
| ...the lines in red removed: checked again, none with a problem | 0 | 0 | PASS |
| ...a cell corrected wrongly is in red again (checked as it is typed) | yes | yes | PASS |
| no class chosen: said above the lines | yes | yes | PASS |
| recording with a stale form is refused | yes | yes | PASS |
| Record balances: the six good lines recorded, back to the page with the upload | yes | yes | PASS |
| ...two recurring bills, an installment contract, a one-time bill and two share capital bills | [2,1,1,2] | [2,1,1,2] | PASS |
| ...kept as an upload: its number, the file, 6 balances, 1,315.00 | yes | yes | PASS |
| ...each recurring, installment and one-time balance with its invoice dated the bill date, Dr A/R, Cr 39999 Legacy Water Balances Clearing | 4 | 4 | PASS |
| ...the share capital balances with no journal entry (four documents for six balances) | 4 | 4 | PASS |
| ...a material's balance moves no stock | 5.00 | 5.00 | PASS |
| ...account A, not enrolled in the plan: its recurring balance on an ended subscription | ended | ended | PASS |
| ...account F, enrolled: on its active subscription | active | active | PASS |
| ...account B: three monthly installments of 300.00 from the due date | [["2026-12-29","300.00"],["2027-01-29","300.00"],["2027-02-28","300.00"]] | [["2026-12-29","300.00"],["2027-01-29","300.00"],["2027-02-28","300.00"]] | PASS |
| the upload listed with its lines, the bill each made and what is still unpaid | yes | yes | PASS |
| the same file read again: every balance recorded is in red (uploaded already), with the two lines of before | 8 | 8 | PASS |
| ...naming the upload | yes | yes | PASS |
| the cashier lists account D's one-time balance | yes | yes | PASS |
| ...collects it in full: the bill paid, its invoice settled | yes | yes | PASS |
| ...and the first installment of account B's balance | yes | yes | PASS |
| ...account E's share capital balance is an open item (collected as a deposit) | yes | yes | PASS |
| the page follows the rights of the roles (a cashier without the page) | yes | yes | PASS |
| not signed in: refused | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v56 Consolidated Import: members with their savings, loans and bill balances from one file, reviewed in the database, then saved

| Check | Expected | Actual | Result |
|---|---|---|---|
| Members & Others > Consolidated Import opens: the file, the format, the templates | yes | yes | PASS |
| ...in the menu after Opening Balances Import | yes | yes | PASS |
| Member Center: a Consolidated Import button | yes | yes | PASS |
| Import members: a Consolidated Import button | yes | yes | PASS |
| Import savings: a Consolidated Import button | yes | yes | PASS |
| Import loans: a Consolidated Import button | yes | yes | PASS |
| Upload Bill Balances: a Consolidated Import button | yes | yes | PASS |
| the CSV template of one row per member: the member, two savings accounts on the row | yes | yes | PASS |
| ...the Excel templates of both layouts | yes | yes | PASS |
| a file started: its number, sent in pieces of 1,048,576 bytes | yes | yes | PASS |
| ...a piece out of order refused | yes | yes | PASS |
| ...the whole file kept | 559 | 559 | PASS |
| ...read into the database, to the page of the file | yes | yes | PASS |
| ...its rows kept in the database, not in the browser | 4 | 4 | PASS |
| the page of the file: the columns recognised, the values for the blank cells, the kinds of lines | yes | yes | PASS |
| every line checked in steps: 3 members, 4 savings accounts, 1 bill balance; 2 lines in red | yes | yes | PASS |
| ...the member in red: its date of birth (red cell) | yes | yes | PASS |
| ...corrected in the review: checked again at once, good | yes | yes | PASS |
| ...the savings balance "abc" in red | yes | yes | PASS |
| a member removed with its savings account | yes | yes | PASS |
| ...put back | 2 | 2 | PASS |
| ...its balance corrected: no line in red | 0 | 0 | PASS |
| ...the class of the bill balance asked above the lines | yes | yes | PASS |
| the values for the blank cells kept (every line to be checked again) | yes | yes | PASS |
| a user without the right may not save (a cashier without Create) | yes | yes | PASS |
| saving refused until the lines are checked again | yes | yes | PASS |
| ...checked again: ready | yes | yes | PASS |
| Save: every member saved, in steps | yes | yes | PASS |
| ...three Active members | [["E56-001","active"],["E56-002","active"],["E56-003","active"]] | [["E56-001","active"],["E56-002","active"],["E56-003","active"]] | PASS |
| ...the first two the same persons as the holders of their water-service accounts | yes | yes | PASS |
| ...their share capital accounts with their balances (two for the first member, one on the row under it) | [["E56-001","1500.00"],["E56-001","250.00"],["E56-002","800.00"],["E56-003","600.00"]] | [["E56-001","1500.00"],["E56-001","250.00"],["E56-002","800.00"],["E56-003","600.00"]] | PASS |
| ...the first member's one-time balance on its water account | 320.00 | 320.00 | PASS |
| ...every voucher balanced | yes | yes | PASS |
| the page of the file: Saved, what each line became | yes | yes | PASS |
| ...each savings line with its account no. | yes | yes | PASS |
| ...saved once | yes | yes | PASS |
| the files read: listed with their state | yes | yes | PASS |
| not signed in: refused | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v57 Bill Accounts Center, the import of the chart of accounts, the address sub-group on the member form, the water bill receipt on Letter paper

| Check | Expected | Actual | Result |
|---|---|---|---|
| Water Billing > Billing > Bill Accounts Center opens on the open bills: Account No., Name, Description, Bill Date, Invoice No., Due Date, Amount, Paid, Balance, Status | yes | yes | PASS |
| ...in the menu after Billing Management | yes | yes | PASS |
| ...the filters: bill status, bill code, zone, address sub-group, members or customers, bill type, bill dates, sort | yes | yes | PASS |
| the open bills of an account: the same invoices and balance as its Statement of Account | [4,"160.25"] | [4,"160.25"] | PASS |
| ...the search as you type answers the lines and their totals | yes | yes | PASS |
| Export to CSV: the columns of the center, a line per bill, the total | yes | yes | PASS |
| Export to Excel: a workbook | yes | yes | PASS |
| Print / PDF: the bills found, landscape, with the totals | yes | yes | PASS |
| Statement (a line of the center): the Individual Statement of Account of the account | yes | yes | PASS |
| not signed in: no bills | yes | yes | PASS |
| Financial > Chart of Accounts: Import beside New account | yes | yes | PASS |
| ...the CSV template | yes | yes | PASS |
| ...the file read for review: four lines, two in red with their reasons, nothing saved | yes | yes | PASS |
| ...checked again as the cells change (the line removed is gone, the bad type still red) | yes | yes | PASS |
| ...saved: the accounts on the chart, the sub-account under its main account | yes | yes | PASS |
| Member Information > Water Defaults: the address sub-group box with Rename and Add in it | yes | yes | PASS |
| ...a new sub-group added from the box | yes | yes | PASS |
| ...the chosen one renamed from the box: the member and its water-service account take the new name | yes | yes | PASS |
| the water bill / collection receipt on plain paper: Letter, portrait, the two copies one above the other | yes | yes | PASS |
| ...printed with no margins of the browser (no header or footer), black text, bold Courier New | yes | yes | PASS |
| ...on a pre-printed form (version 61): the water bill form 8.5 x 4 in, the entries in black Arial Bold | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v58 Consolidated Import: the cut-off date of each row, time deposits in the file

| Check | Expected | Actual | Result |
|---|---|---|---|
| Consolidated Import: five kinds, time deposits among them; the format explains the Cut-Off Date column and the time deposit columns | yes | yes | PASS |
| Import time deposits: a Consolidated Import button | yes | yes | PASS |
| the template of rows under the member: a time deposit on its own row, the cut-off date in the last column | yes | yes | PASS |
| the file read: the columns Cut-Off Date and the time deposit columns recognised, a Time deposits tab | yes | yes | PASS |
| every line checked: 2 members, 3 savings accounts, 1 time deposit (20,000.00); 1 line in red | yes | yes | PASS |
| ...the member whose cut-off date is not a date: in red, its cell | yes | yes | PASS |
| ...corrected in the review: no line in red | 0 | 0 | PASS |
| the time deposit line: its principal, accrued interest, date deposited, term and rate; dated by the member's cut-off date | yes | yes | PASS |
| ...the savings line of the row under the member with a cut-off date of its own | [null,"2026-12-05",null] | [null,"2026-12-05",null] | PASS |
| ...checked again: ready | yes | yes | PASS |
| Save: both members saved | yes | yes | PASS |
| the balances entered on their cut-off dates: the member's, the row's own, the date corrected | [["E58-001","time_deposit","2026-11-27","20000.00"],["E58-001","share_capital","2026-11-27","1000.00"],["E58-001","share | [["E58-001","time_deposit","2026-11-27","20000.00"],["E58-001","share_capital","2026-11-27","1000.00"],["E58-001","share_capital","2026-12-05","500.00"],["E58-0 | PASS |
| the time deposit placed Active: principal, rate, term, date deposited, maturity date, accrued interest | ["20000.00","4.5000",180,"2026-10-28","2027-04-26","active","55.25"] | ["20000.00","4.5000",180,"2026-10-28","2027-04-26","active","55.25"] | PASS |
| ...its accrued interest booked on the cut-off date | ["2026-11-27","55.25"] | ["2026-11-27","55.25"] | PASS |
| ...every voucher balanced | yes | yes | PASS |
| the page of the file: Saved, with its time deposit, a link to the Time Deposit Center | yes | yes | PASS |
| ...the time deposit line with its certificate | yes | yes | PASS |
| the Time Deposit Center lists it | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v59 Account Types: the name of a built-in type can be changed

| Check | Expected | Actual | Result |
|---|---|---|---|
| the page of the built-in type Fixed Asset: its Name can be written in (not read-only), Behaves as stays Fixed Asset (read-only) | yes | yes | PASS |
| ...the "Use the original name" button is hidden while the name is the original one | yes | yes | PASS |
| saved from the page: the new name; it still behaves as Fixed Asset, built-in, active | ["Property and Equipment","Fixed Asset",1,1] | ["Property and Equipment","Fixed Asset",1,1] | PASS |
| ...the page says so, under its new name, with the button back to the original name | yes | yes | PASS |
| ...in the audit trail with the old name and the new one | yes | yes | PASS |
| Account Types lists it by its new name, built-in, behaving as itself, originally Fixed Asset | yes | yes | PASS |
| the Chart of Accounts shows its accounts as Property and Equipment | yes | yes | PASS |
| the account form offers it by its new name | yes | yes | PASS |
| the Balance Sheet: its part is Property and Equipment (no fixed asset entry: not shown) | yes | yes | PASS |
| a type of your own named Fixed Asset is refused with the reason | yes | yes | PASS |
| back to its original name from the page | Fixed Asset | Fixed Asset | PASS |
| ...Account Types lists it as before | yes | yes | PASS |

## v60 The accounting update (G-SMaRT Accounting versions 35 to 40)

| Check | Expected | Actual | Result |
|---|---|---|---|
| a report has Print and Save as PDF, side by side (no "Print / PDF") | yes | yes | PASS |
| Save as PDF: a PDF file of the report, with its title and totals | yes | yes | PASS |
| ...recorded in the audit trail | 1 | 1 | PASS |
| the print page: Print, Save as PDF and Back | yes | yes | PASS |
| General Ledger: the Cashier filter, the heading naming the cashier | yes | yes | PASS |
| Write Checks: the page knows what the user may add, the payee box and the Customer / Supplier column have "Add new" | yes | yes | PASS |
| the customer form in the window: no menu, no top bar, the typed name filled in, Save and Cancel only | yes | yes | PASS |
| saved in the window: the customer is made and handed back to the transaction (postMessage) | yes | yes | PASS |
| an account added from a bank account box: the types that behave as Bank only | yes | yes | PASS |
| an item in the window | yes | yes | PASS |
| Inventory Center: one New item button with every kind of item | yes | yes | PASS |
| Make Journal Entries: the form sends files, the Attachments box | yes | yes | PASS |
| saved with its two files | ["signed JV.pdf","receipt.txt"] | ["signed JV.pdf","receipt.txt"] | PASS |
| ...the message says so | yes | yes | PASS |
| the entry's page lists them with View and Download | yes | yes | PASS |
| Download: the file as it was attached, byte for byte | yes | yes | PASS |
| the list of journal entries: a paper clip with 2 beside it | yes | yes | PASS |
| Add files on the saved entry: a program file is refused with the reason | yes | yes | PASS |
| Remove: one file left, in the audit trail | [1,1] | [1,1] | PASS |
| Write Checks: the supplier of the expense line on its general ledger line | 24 | 24 | PASS |
| FB POS Menu & Groups: a group added | yes | yes | PASS |
| pos.fb opens | yes | yes | PASS |
| pos.fb_menu opens | yes | yes | PASS |
| rpt.pos_cash_count opens | yes | yes | PASS |
| pos.receipts opens | yes | yes | PASS |
| pos.shifts opens | yes | yes | PASS |
| POS Receipts: dates with times and the Cashier filter | yes | yes | PASS |
| Disassemble / Process Items: the 2% rule on the form | yes | yes | PASS |
| the three settings of the costs | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v61 The water bill form (workbook v25)

| Check | Expected | Actual | Result |
|---|---|---|---|
| a fresh install prints the water bill Pre-Printed, recorded once | ["preprinted",1] | ["preprinted",1] | PASS |
| Print Receipt (Collections opens it with autoprint=1): the water bill form 8.5 x 4 in printed Portrait, printing at once, with no margins of the browser | yes | yes | PASS |
| ...only the entries, in black Arial Bold: no frame, no title, no label of the form | yes | yes | PASS |
| ...two copies side by side on one row: the COWASSCO's copy on the left, the Consumer's 4.18 in to its right, at the same height | yes | yes | PASS |
| ...WATER FEE, ARREARS, CASH TENDERED and CHANGE beside their amounts; the total on both copies | yes | yes | PASS |
| ...the whole receipt on plain paper one click away | yes | yes | PASS |
| Receipt Layout Setup: the water bill form on Paper, Arial Bold on Font, the default layout | yes | yes | PASS |
| ...its test page: the sample on the water bill form | yes | yes | PASS |

## v63 Consolidated Import: the water rate code and pipe size in the templates

| Check | Expected | Actual | Result |
|---|---|---|---|
| the format names the water columns: water_account_no, or water_rate_code and water_pipe_size to open an account | yes | yes | PASS |
| the CSV template (wide): water_rate_code and water_pipe_size right after water_account_no | ["water_account_no","water_rate_code","water_pipe_size"] | ["water_account_no","water_rate_code","water_pipe_size"] | PASS |
| the CSV template (long): water_rate_code and water_pipe_size right after water_account_no | ["water_account_no","water_rate_code","water_pipe_size"] | ["water_account_no","water_rate_code","water_pipe_size"] | PASS |
| ...the second example member (no water account no.) opens a water-service account: a rate code and an active pipe size of a complete tariff | yes | yes | PASS |
| the Excel template: the two columns formatted as Text (1/2 typed in Excel stays 1/2) | [15,16] | [15,16] | PASS |
| ...the same columns and examples as the CSV template | [["member_no","last_name","first_name","middle_name","birth_date","gender","civil_status","member_type","membership_date | [["member_no","last_name","first_name","middle_name","birth_date","gender","civil_status","member_type","membership_date","barangay","city","province","mobile", | PASS |
| ...the Columns sheet lists every rate code on file with the words to write and its pipe sizes | yes | yes | PASS |
| ...read back: the second member good, "A water-service account is opened for the member" with the rate code and pipe size of the template | yes | yes | PASS |
| ...the file closed, nothing saved | cancelled | cancelled | PASS |

## v64 Member Information: the balances by product and by transaction; the member lists and the statements by class

| Check | Expected | Actual | Result |
|---|---|---|---|
| the member panel: Share capital, Savings, Time deposits, Loans and Water bills open by product | ["share","savings","td","loans","water"] | ["share","savings","td","loans","water"] | PASS |
| ...Water bills with the open balance of the member's bills, in a panel of five | yes | yes | PASS |
| each balance by product (the window's view: a part of a page, no layout) | yes | yes | PASS |
| ...the water bills one row per bill date (version 74): a line that opens its bill | yes | yes | PASS |
| a bill opens its invoice and payments, with the balance after each | yes | yes | PASS |
| a bill code the member has no bill of opens nothing | yes | yes | PASS |
| share capital by product, then its deposits, dividends and withdrawals | yes | yes | PASS |
| Print: the view on a page of its own, with the cooperative's heading, printed on load | yes | yes | PASS |
| the link of a report: Member Information with the window opening on the view | yes | yes | PASS |
| a user who does not open Member Information gets no balance | yes | yes | PASS |
| Member Master List: a Water bills column, the amounts opening the member's water bills | yes | yes | PASS |
| Member Master List per Detailed Account opens | yes | yes | PASS |
| Statement of Financial Condition by Class opens | yes | yes | PASS |
| Statement of Operations by Class opens | yes | yes | PASS |
| Statement of Changes in Equity by Class opens | yes | yes | PASS |
| ...the detailed accounts in groups (paid-up capital, savings deposits ...) | yes | yes | PASS |
| ...the Statement of Financial Condition by Class: a column for each class and the Total | yes | yes | PASS |
| the Report Center lists each new report right after the report it comes from | yes | yes | PASS |

## 7.4c Period close

| Check | Expected | Actual | Result |
|---|---|---|---|
| the billing period is closed | closed | closed | PASS |
| a reading in a closed period is refused | yes | yes | PASS |

## v65 Loan Products: import loan products (.xls, .xlsx, .csv), reviewed and corrected before the upload; delete a product made by mistake

| Check | Expected | Actual | Result |
|---|---|---|---|
| Loans > Setup > Loan Products: Import loan products beside New loan product | yes | yes | PASS |
| Import loan products: a CSV file or an Excel workbook (.csv, .xlsx, .xls), the Excel and the CSV templates | yes | yes | PASS |
| ...the columns explained, the details folded under the parts of the product's page | yes | yes | PASS |
| ...the Excel template: a workbook | yes | yes | PASS |
| ...with its Import, Columns and Lists sheets | yes | yes | PASS |
| ...the CSV template | yes | yes | PASS |
| an Excel 97-2003 workbook (.xls) read for review: three products, the one with a zero rate not said to be meant in red, nothing saved | yes | yes | PASS |
| ...each product's details as a form under its row (Details), in the parts of the product's page; the rate typed 12% read as 12 | yes | yes | PASS |
| ...checked again as the cells change: the zero rate still in red | yes | yes | PASS |
| ...corrected in its details (Zero-interest product: Yes): every row ready | yes | yes | PASS |
| Upload: the three products on Loan Products, as reviewed | yes | yes | PASS |
| ...the same upload sent again (Back, refresh) uploads nothing | yes | yes | PASS |
| the list: Delete and a box for the products with no loan released, none for the one with a loan | yes | yes | PASS |
| ...the product's page of the one with a loan: no Delete, the reason why | yes | yes | PASS |
| ...deleting it is refused all the same | yes | yes | PASS |
| the product's page of one with no loan: Delete, with the window that asks the reason | yes | yes | PASS |
| ...without a reason: refused, back on the product | yes | yes | PASS |
| ...a user without the Delete right of Loan Products cannot delete | yes | yes | PASS |
| ...nor import | yes | yes | PASS |
| Delete the selected (two products, one reason): both deleted, in the audit trail with the reason | yes | yes | PASS |

## v66 Collections (Cashier): Installment Billing, One-Time Billing and Fixed Share Capital Billing for the member under collection

| Check | Expected | Actual | Result |
|---|---|---|---|
| the Receivables card offers Installment Billing, One-Time Billing and Fixed Share Capital Billing, with their window | yes | yes | PASS |
| ...not for a cashier without the Create right of those billing pages (the collection works as before) | yes | yes | PASS |
| the cashier's search finds an account with nothing open yet, to bill it (VISMANOS, SWITZENDEE) | yes | yes | PASS |
| ...a cashier who may not bill finds only the accounts with open items, as before | yes | yes | PASS |
| One-Time Billing window: the account under collection filled in, the bill codes (not the water bill's) | yes | yes | PASS |
| ...an unknown billing is refused | 400 | 400 | PASS |
| ...an account not found is refused | 404 | 404 | PASS |
| ...a cashier without the Create right of One-Time Billing is refused (403) | yes | yes | PASS |
| a bill without its class is refused in JSON (422), nothing saved | yes | yes | PASS |
| One-Time Billing from the cashier: the two charges saved, answered in JSON with their bills | yes | yes | PASS |
| ...each with its journal entry (an invoice of the class chosen), as on the One-Time Billing page | yes | yes | PASS |
| ...listed at the cashier at once, each found by its bill (the collection form ticks them) | 2 | 2 | PASS |
| ...the One-Time Billing page's own form is answered as before (back to its page with the reason) | yes | yes | PASS |
| ...a cashier without the right cannot save one by the endpoint either (JSON 403) | yes | yes | PASS |
| Installment Billing from the cashier: payments that do not add up to the total are refused in JSON, nothing saved | yes | yes | PASS |
| ...saved with its three payments, answered in JSON with the contract | yes | yes | PASS |
| ...its payments listed at the cashier, found by their contract (the first is ticked) | ["150.00","100.00","50.00"] | ["150.00","100.00","50.00"] | PASS |
| Fixed Share Capital Billing window: the member of the account with its open share capital account, not yet on fixed billing, and the form token | yes | yes | PASS |
| ...saved in JSON: on fixed billing, the bill of this month posted at once (no journal entry), a new form token | yes | yes | PASS |
| ...its bill listed at the cashier, found by its billing | 1 | 1 | PASS |
| ...the same form sent again is refused (its token was used) | yes | yes | PASS |
| ...the window shows the account already on fixed billing, and a second billing of it is refused | yes | yes | PASS |
| ...an account that is no member of the cooperative: no member to bill | yes | yes | PASS |
| the cashier then collects the two charges and the first payment of the contract on one receipt | yes | yes | PASS |
| ...and the share capital bill of account B | yes | yes | PASS |

## v67 Imported Records: the savings, loans, time deposits and water bill balances of the imports corrected or deleted

| Check | Expected | Actual | Result |
|---|---|---|---|
| Members & Others > Imported Records opens: the four kinds, the list, the window | yes | yes | PASS |
| ...in the menu after Consolidated Import | yes | yes | PASS |
| ...its loans tab | yes | yes | PASS |
| ...its td tab | yes | yes | PASS |
| ...its water tab | yes | yes | PASS |
| Opening Balances Import: an Imported Records button | yes | yes | PASS |
| Consolidated Import: an Imported Records button | yes | yes | PASS |
| Import savings: an Imported Records button | yes | yes | PASS |
| Import loans: an Imported Records button | yes | yes | PASS |
| Import time deposits: an Imported Records button | yes | yes | PASS |
| Upload Bill Balances: an Imported Records button | yes | yes | PASS |
| a savings balance of the Consolidated Import (v56) read for the window: its account, cut-off date and import | yes | yes | PASS |
| ...a correction without its reason is refused (422), nothing changed | yes | yes | PASS |
| ...a user without the Edit right on Imported Records is refused (the cashier does not have the page: access denied) | yes | yes | PASS |
| ...corrected: the entry 1625.00, an adjusting voucher on the cut-off date, kept with its reason | yes | yes | PASS |
| ...the page lists the correction with its voucher | yes | yes | PASS |
| a time deposit of the Consolidated Import (v58): a term of 9 months worked out in the window | yes | yes | PASS |
| ...saved: its term, maturity date and value | yes | yes | PASS |
| a loan of Import Loans read for the window: what the import was given | yes | yes | PASS |
| ...semi-monthly for 15 months worked out in the window: 30 amortizations | yes | yes | PASS |
| ...made again: the schedule of the corrected mode and term, the same principal balance | yes | yes | PASS |
| ...past due interest 150.00 and penalties 40.00 added | yes | yes | PASS |
| ...deleted: cancelled, its principal balance taken back from Loans Receivable | yes | yes | PASS |
| an uploaded one-time balance: 50.00 more, its invoice voided and the corrected one "-R" posted | yes | yes | PASS |
| ...deleted: the bill marked deleted, no invoice left | yes | yes | PASS |
| ...listed with the deleted ones | yes | yes | PASS |
| the correction vouchers balance and are not voided on their own | yes | yes | PASS |

## v68 Imported Records by import and by product; Teller > Water Bill Collection

| Check | Expected | Actual | Result |
|---|---|---|---|
| a Consolidated Import of two members, each with a loan and a one-time bill balance, saved | yes | yes | PASS |
| Loans, tab Consolidated Import: its 2 loan(s), the tab on, its product shown, no loan of Import Loans | yes | yes | PASS |
| ...the two loans of the file among them | yes | yes | PASS |
| ...the tabs: All imports (2) and each import that brought loans ({"ci":2,"own":0,"obi":0}) | yes | yes | PASS |
| ...filtered by the loan product "V65A Salary Loan V65": its 2 loan(s), the choice made | yes | yes | PASS |
| Water Bills: the Bill code filter with each bill code by its code and its name, and how many | yes | yes | PASS |
| ...one bill code chosen: only its bills (5) | yes | yes | PASS |
| ...found by the bill's name ("Membership Fee") | yes | yes | PASS |
| ...tab Consolidated Import: 2 bill balance(s), Upload Bill Balances 6 | yes | yes | PASS |
| ...tab Consolidated Import with bill code MEMBERSHIP FEE: the two bill balances of the file | yes | yes | PASS |
| Savings: the Savings product filter; an import it does not know is no filter | yes | yes | PASS |
| Time Deposits: the Time deposit product filter | yes | yes | PASS |
| the menu: Teller > Water Bill Collection with Collection Management, Collections (Cashier), Payment History and Disconnection Management, before its reports | yes | yes | PASS |
| ...Water Billing without them, its other pages there | yes | yes | PASS |
| Collections (Cashier) opens with the Teller menu open on it | yes | yes | PASS |
| ...a page of Water Billing still opens the Water Billing menu | yes | yes | PASS |
| the cashier: Collections (Cashier) as before, under Teller > Water Bill Collection | yes | yes | PASS |
| Page Access Configuration lists Collections (Cashier) under Teller | yes | yes | PASS |

## v69 Financial > Reporting; Imported Records: View Amortization, View Ledger, Print (Save as PDF), Export to Excel; Import Fixed Assets

| Check | Expected | Actual | Result |
|---|---|---|---|
| the menu: Financial > Reporting (Report Center, Memorized Reports, Saved Report Layouts) before Lists, open on the Report Center | yes | yes | PASS |
| ...the Home menu without them (Home Dashboard, Find) | yes | yes | PASS |
| Memorized Reports and Saved Report Layouts open as before | yes | yes | PASS |
| ...and the water pages' menu shows Financial > Reporting too | yes | yes | PASS |
| Page Access Configuration lists the Report Center under Financial | yes | yes | PASS |
| Imported Records > Loans: each loan with View Amortization and View Ledger | yes | yes | PASS |
| ...and the window that corrects a loan has them in its footer | yes | yes | PASS |
| View Amortization: the amortization schedule of loan E68-LN-1, its 12 amortizations | yes | yes | PASS |
| View Ledger: the loan ledger, Passbook View and View All | yes | yes | PASS |
| ...printed on a page of its own | yes | yes | PASS |
| ...only an imported loan | yes | yes | PASS |
| Print and Export to Excel beside the tabs, with the filters of the list | yes | yes | PASS |
| Print: a print preview of the 2 loans of the Consolidated Import (every page), with Save as PDF and Print | yes | yes | PASS |
| ...the total line: how many, the balances added up | yes | yes | PASS |
| Save as PDF: a PDF file of the same records | yes | yes | PASS |
| Export to Excel: a workbook with the title, the filters, the columns and a row for each loan, the total last | yes | yes | PASS |
| ...the amounts as numbers (the principal balances add up to 27,000.00) | yes | yes | PASS |
| Water Bills printed by bill code: the 2 bills of MEMBERSHIP FEE of the Consolidated Import, each with its bill code and name | yes | yes | PASS |
| ...exported to Excel too | yes | yes | PASS |
| Imported Savings: the print preview of the 9 records | yes | yes | PASS |
| Imported Time Deposits: the print preview of the 1 records | yes | yes | PASS |
| a user without the Print/Export right signs in | yes | yes | PASS |
| ...sees the loans and their schedule and ledger, but no Print or Export to Excel, and cannot export by the address | yes | yes | PASS |
| Fixed Asset Register: Import Fixed Assets before New asset | yes | yes | PASS |
| Import Fixed Assets: a CSV file or an Excel workbook, the Excel and CSV templates, how the general ledger records them | yes | yes | PASS |
| ...the Excel template: a workbook | yes | yes | PASS |
| ...the CSV template | yes | yes | PASS |
| the file read for review: four assets, two in red with their reasons, nothing saved | yes | yes | PASS |
| ...each asset's other details as a form under its row (Details); the life and method of the category, the date chosen for the file | yes | yes | PASS |
| ...the bad row removed; checked as the cells change: the category still in red | yes | yes | PASS |
| ...the category chosen: every row ready | yes | yes | PASS |
| Upload: the three assets on the Fixed Asset Register, as reviewed, each with its opening balance | yes | yes | PASS |
| ...the same upload sent again (Back, refresh) uploads nothing | yes | yes | PASS |
| ...a user without the Create right of the Fixed Asset Register cannot import | yes | yes | PASS |

## v70 Consolidated Import: a water account no. not on file recorded, then its bill balances; savings, time deposits and loans with the numbers of the file; no date of birth for joint and institutional members

| Check | Expected | Actual | Result |
|---|---|---|---|
| the format: a number not on file recorded first, then its bill balances; the numbers of the file; the date of birth of joint and institutional members | yes | yes | PASS |
| the file read: Values for the blank cells with the water rate code and pipe size of the accounts to record | yes | yes | PASS |
| Members: the joint member with no date of birth and a water account no. not on file good: "it is recorded for the member with this number ... then its bill balances are posted to it" | yes | yes | PASS |
| ...the institution (ASN) with no date of birth good | yes | yes | PASS |
| ...the regular member with no date of birth in red, the date of birth cell named | yes | yes | PASS |
| Bill balances: the two balances of the accounts to record good | yes | yes | PASS |
| ...the date of birth entered in the review: no line in red | 0 | 0 | PASS |
| Save: the three members saved | yes | yes | PASS |
| ...water accounts E70-92024A and E70-92024B recorded with the numbers of the file, the members' (the same party), active, no rate code yet | yes | yes | PASS |
| ...their bill balances posted to them | [640,180] | [640,180] | PASS |
| ...no date of birth for the joint and institutional members, the regular member's as entered | [null,null,"1990-02-14"] | [null,null,"1990-02-14"] | PASS |
| ...the savings account, time deposit and loan made with the numbers of the file | [1,1,1] | [1,1,1] | PASS |
| Water Service Accounts lists the account recorded, with No Rate Code | yes | yes | PASS |
| Import Members: the date of birth may be left blank for a joint or institutional member type | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v71 Importation: an overpayment of interest and penalties accepted; a savings account opened for any member type with its balance; a blank time deposit rate filled in from the product

| Check | Expected | Actual | Result |
|---|---|---|---|
| the format: savings and time deposits of any product for any member type, the loans' overpayment of interest and penalties, a blank td_rate filled in | yes | yes | PASS |
| the review: the legend of the cells filled in | yes | yes | PASS |
| Savings (picture 2): the preferred share capital not open to the member type good, "the account is opened all the same" | yes | yes | PASS |
| Time deposits (picture 3): no rate given, good; the rate of the product 5.25 and the term 365 filled in (the file's cells blank) | yes | yes | PASS |
| ...under the product's minimum placement and not open to the member type: taken, said | yes | yes | PASS |
| Loans (picture 1): the interest paid (1,301.05) above the schedule accepted, "Overpayment of interest accepted" | yes | yes | PASS |
| no line in red | 0 | 0 | PASS |
| Save: the member saved | yes | yes | PASS |
| ...the preferred share capital opened Active with its 550.00 | ["active",550] | ["active",550] | PASS |
| ...the time deposit placed at the product's rate, 365 days | [100000,5.25,365] | [100000,5.25,365] | PASS |
| ...the loan: 5,000.00 of principal left, no interest | [5000,0] | [5000,0] | PASS |
| Import Time Deposit: a blank rate filled in with the rate set up on the product; any member type and principal taken | yes | yes | PASS |
| Import Savings: opened also when the product is not open to the member's type | yes | yes | PASS |
| Import Loans: an overpayment of interest or penalties accepted, of the principal not | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v72 Consolidated Import: blank or zero bill balances left out; the billing type from the bill code (the water bill's code a water bill of Post Billing, saved and collectible); codes in any capitals and spacing; a blank time deposit term the product's; a line dated after the cut-off refused

| Check | Expected | Actual | Result |
|---|---|---|---|
| the format: blank or zero bill balances make no line, the billing type from the charge category, the product's term | yes | yes | PASS |
| a line for each bill balance that is not blank or zero (the one-time balance of 0 and the 0.00 left out) | 3 | 3 | PASS |
| ...the review counts the 2 left out | 2 | 2 | PASS |
| the water bill's code (in other capitals and spacing): good, its billing type Water Bill filled in, in the billing period of the former system | yes | yes | PASS |
| a code no recurring plan bills, in small letters: One-Time, filled in | yes | yes | PASS |
| a bill dated after the cut-off date: in red | ["The bill date 12/16/2026 is after the cut-off date (12/14/2026): a balance of the former system is of a bill made by t | ["The bill date 12/16/2026 is after the cut-off date (12/14/2026): a balance of the former system is of a bill made by then."] | PASS |
| the time deposit with no term: the product's term (365 days, not the 366 days between the dates) and its rate, filled in | yes | yes | PASS |
| the review: the legend names the billing type worked out | yes | yes | PASS |
| the late bill removed: no line in red | 0 | 0 | PASS |
| Save: the member saved | yes | yes | PASS |
| ...the water bill of the former system: posted, unpaid, 512.40, in the closed period FORMER-20261214 | [1,0,512.4,"FORMER-20261214","closed"] | [1,0,512.4,"FORMER-20261214","closed"] | PASS |
| ...its invoice posted (collectible at the cashier) | yes | yes | PASS |
| Collections (Cashier): the account's receivables list it as a water bill of the former system | ["Water Bill of the former system (FORMER-20261214)",512.4] | ["Water Bill of the former system (FORMER-20261214)",512.4] | PASS |
| the Bill Accounts Center: "Water bill of the former system", its period | yes | yes | PASS |
| Import Time Deposit: a blank term is the product's term | yes | yes | PASS |
| Upload Bill Balances: its uploads show the water bills (a Water Bill column) | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v73 Consolidated Import: the file as the former system has it ("Associate", an institution with no first name, the Class column, a member with several water accounts, two water bills of one day)

| Check | Expected | Actual | Result |
|---|---|---|---|
| every line good with no class chosen on the page (the Class column gives them) | [0,[],true] | [0,[],true] | PASS |
| the classes to add said once above Save | ["Classes MAIN73 and CREDIT73 (the Class column of the file) are not on Class List: they are added to it when the file i | ["Classes MAIN73 and CREDIT73 (the Class column of the file) are not on Class List: they are added to it when the file is saved, and the journal entries of the  | PASS |
| "Associate" taken as Associate - Individual for the person; the institution with no first name good | yes | yes | PASS |
| each bill on its row's water account | ["E73-W011","E73-W012","E73-W012"] | ["E73-W011","E73-W012","E73-W012"] | PASS |
| the second bill of one account and day: another bill, in its own period FORMER-<date>-2 | yes | yes | PASS |
| the review page shows (no PHP error) | yes | yes | PASS |
| Save: the two members saved | yes | yes | PASS |
| ...the classes added to Class List | 2 | 2 | PASS |
| ...the person an Associate - Individual, the institution an institutional member | ["Associate - Individual","Associate - Institutional","institutional"] | ["Associate - Individual","Associate - Institutional","institutional"] | PASS |
| ...the member's two water accounts, each with its bills | [["E73-W011",1,441.7],["E73-W012",2,265.5]] | [["E73-W011",1,441.7],["E73-W012",2,265.5]] | PASS |
| ...the savings balances posted under their rows' classes | ["CREDIT73","MAIN73"] | ["CREDIT73","MAIN73"] | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v74 Member Center: Per account and the Water Bill column; the water bills one row per bill date; Consolidated Import: Show only with problem; Batch Member Edit

| Check | Expected | Actual | Result |
|---|---|---|---|
| Member Center, Per account Water Bill: the member with water-service accounts; the Water Bill column with the open balance of its bills (707.20), opening its bills | yes | yes | PASS |
| ...Per account Loans: not that member (no loan) | yes | yes | PASS |
| ...and a button to Batch Member Edit | yes | yes | PASS |
| Member Information > Water bills: one row per bill, never added up per account (three bills of two accounts, two of them on one date) | 3 | 3 | PASS |
| ...each with its bill date | 3 | 3 | PASS |
| ...a row opens that bill alone: 120.00 | yes | yes | PASS |
| Show only with problem: the problems of the members, each once with its lines (the member type of two lines one problem), the lines in red counted once | yes | yes | PASS |
| ...a problem chosen: its two lines alone | ["Zamora","Yap"] | ["Zamora","Yap"] | PASS |
| ...the switch Show only with problem on the review, beside the tabs | yes | yes | PASS |
| Batch Member Edit opens: the member found, the details chosen as columns | yes | yes | PASS |
| ...again with no choice: the details chosen before (kept for the session) | yes | yes | PASS |
| Save: the member saved | yes | yes | PASS |
| ...as kept | ["F","E74 Vendor"] | ["F","E74 Vendor"] | PASS |
| ...a wrong value: said on its cell, nothing saved | yes | yes | PASS |
| Set for all, every member found: done in steps, the member changed | yes | yes | PASS |
| ...a member's own detail (a name): refused | yes | yes | PASS |
| a user without Batch Member Edit cannot save there | yes | yes | PASS |
| trial balance: debits = credits | 0.00 | 0.00 | PASS |

## v75 Collections (Cashier): the Water Account No. being paid, over the receivables and with each name found

| Check | Expected | Actual | Result |
|---|---|---|---|
| the search by name: the member's two water-service accounts of one name, each with its Water Account No. | ["E73-W011","E73-W012"] | ["E73-W011","E73-W012"] | PASS |
| ...those two | ["E73-W011","E73-W012"] | ["E73-W011","E73-W012"] | PASS |
| the search by the Water Account No.: that account alone | [[121736,"E73-W012"]] | [[121736,"E73-W012"]] | PASS |
| ...for the cashier too (an account with open items) | ["E73-W011"] | ["E73-W011"] | PASS |
| the page opened on an account (as from the Bill Accounts Center): Receivables for, then Water Account No. E73-W012; the search by water account no. | yes | yes | PASS |
| ...the billing window over it names the Water Account No. too | yes | yes | PASS |
| the Help Center explains it (Collect a full or partial customer payment) | yes | yes | PASS |

## v76 User Accounts: the user's Default Class; every new transaction the user opens starts on it (Cash and Check Vouchers, Journal Voucher, savings, loans, water billing ...); none, no class is chosen

| Check | Expected | Actual | Result |
|---|---|---|---|
| New user: the Default Class box under the inventory sites, as drawn (label, the Class List, "No default class") | yes | yes | PASS |
| saved with the user (the Default Class chosen) | 3 | 3 | PASS |
| ...the audit trail records it by its name | yes | yes | PASS |
| the user's page shows it | 3 | 3 | PASS |
| the list of users shows each one's Default class | yes | yes | PASS |
| Settings > Point of Sale shows the same Default class for the user | 3 | 3 | PASS |
| the user signs in (and sets their own password) | yes | yes | PASS |
| every new transaction the user opens starts on their Default Class | {"Cash Voucher":"3","Check Voucher (Write Checks)":"3","Journal Voucher (Make Journal Entries)":"3","Invoice":"3","Recei | {"Cash Voucher":"3","Check Voucher (Write Checks)":"3","Journal Voucher (Make Journal Entries)":"3","Invoice":"3","Receive Payments":"3","Make Deposits":"3","Sa | PASS |
| a saved journal entry with no class, opened again: it keeps none (only new ones start on the Default Class) |  |  | PASS |
| the user changed the class on the form: the entry is saved with the class they chose | 2 | 2 | PASS |
| the Default Class cleared on the user's page |  |  | PASS |
| with none, the system chooses no class on any transaction (the user picks it) | {"Cash Voucher":"","Check Voucher (Write Checks)":"","Journal Voucher (Make Journal Entries)":"","Invoice":"","Receive P | {"Cash Voucher":"","Check Voucher (Write Checks)":"","Journal Voucher (Make Journal Entries)":"","Invoice":"","Receive Payments":"","Make Deposits":"","Savings  | PASS |
| the User's Manual explains the Default Class (User Accounts) | yes | yes | PASS |

## v77 The system as an app (PWA): manifest.php, sw.js and offline.html next to index.php, the icons, the head tags, Install app in the top bars and Install the app on the log-in page

| Check | Expected | Actual | Result |
|---|---|---|---|
| manifest.php answers valid JSON (application/manifest+json), with no log-in and nothing else in it | yes | yes | PASS |
| the system's name, its short name, opens on index.php in this folder, full screen (standalone), the bar colours | ["G-SMaRT Integrated Cooperative System","G-SMaRT ICS","./index.php","./","standalone","#212529","#f7f8fa"] | ["G-SMaRT Integrated Cooperative System","G-SMaRT ICS","./index.php","./","standalone","#212529","#f7f8fa"] | PASS |
| icons 192 and 512, "any" and "maskable", each the size it says | ["any 192x192","any 512x512","maskable 192x192","maskable 512x512"] | ["any 192x192","any 512x512","maskable 192x192","maskable 512x512"] | PASS |
| apple-touch-icon (180) and favicon (32) | {"assets/icons/apple-touch-icon.png":true,"assets/icons/favicon-32.png":true} | {"assets/icons/apple-touch-icon.png":true,"assets/icons/favicon-32.png":true} | PASS |
| sw.js next to index.php: pages are never kept, offline.html when there is no connection, only assets/ kept, forms sent and downloads left to the browser | yes | yes | PASS |
| offline.html: No internet connection, a Try again button, and nothing it needs from elsewhere | yes | yes | PASS |
| log-in page: the manifest, apple-touch-icon, theme-color and iPhone tags in the head | {"manifest":true,"theme":true,"apple":true,"pwa.js":true} | {"manifest":true,"theme":true,"apple":true,"pwa.js":true} | PASS |
| log-in page: the Install the app box (hidden inside the installed app) | yes | yes | PASS |
| a page of the system: the same tags in the head | {"manifest":true,"theme":true,"apple":true,"pwa.js":true} | {"manifest":true,"theme":true,"apple":true,"pwa.js":true} | PASS |
| ...and Install app in the top bar | yes | yes | PASS |
| the User's Manual: the same tags in the head | {"manifest":true,"theme":true,"apple":true,"pwa.js":true} | {"manifest":true,"theme":true,"apple":true,"pwa.js":true} | PASS |
| a water page: the tags put in its head from the shared frame, and Install app in its top bar | yes | yes | PASS |
| pwa.js: sw.js registered on https or localhost only; the browser's install window, or the steps for Chrome, Edge, Android, iPhone, with "needs https or localhost" | yes | yes | PASS |

## v78 Reading Entry: the Previous Reading typed at most twice an account; Collections (Cashier) > Reading Entry billed at once; Imported Records > Delete selected; New member says why it cannot be saved

| Check | Expected | Actual | Result |
|---|---|---|---|
| Reading Entry: the Previous Reading box can be opened for typing, with its note and Use the last reading; the batch column and its note | yes | yes | PASS |
| an account of the new system read for the first time: its box can be typed, 2 times left | yes | yes | PASS |
| saved with the previous reading typed (2,000): 18 m3, marked typed | yes | yes | PASS |
| ...Recorded Readings carries the mark (typed) | yes | yes | PASS |
| the unposted typed reading can still be changed (the same time), whatever is left | yes | yes | PASS |
| an account whose previous reading was typed twice: the box is locked, Locked said | yes | yes | PASS |
| ...a typed previous reading sent anyway is refused by the server (422), nothing saved | yes | yes | PASS |
| Batch Reading: each row says whether its Prev Reading can be typed (the typed one marked) | yes | yes | PASS |
| reading_history.php: a typed previous reading is marked "typed" | yes | yes | PASS |
| billing_history.php: a typed previous reading is marked "typed" | yes | yes | PASS |
| Collections (Cashier): Reading Entry in Bill this member now, first, with its window | yes | yes | PASS |
| its form: the open periods, the one ended without a reading of the account chosen first, its previous reading typeable | yes | yes | PASS |
| ...a period not ended yet is listed but cannot be billed | yes | yes | PASS |
| the bill worked out as the reading is typed (21 m3: the account's tariff) | yes | yes | PASS |
| ...saved without the form token: refused, nothing saved | yes | yes | PASS |
| ...a bill date before the end of the period: refused in words, nothing saved (one transaction) | yes | yes | PASS |
| saved: the reading (previous typed 3,000, present 3,021) posted at once as the water bill, the period end + 15 days, the class | yes | yes | PASS |
| ...its invoice posted, balanced | yes | yes | PASS |
| ...listed in the receivables of the collection, ready to be paid | yes | yes | PASS |
| ...the period is billed now: not offered again | yes | yes | PASS |
| ...saved again: refused (already billed) | yes | yes | PASS |
| the cashier without the rights of Reading Entry and Post Billing: refused, and no button | yes | yes | PASS |
| Imported Records: a box to tick on each record, the box of the page, the bar and the window of Delete selected | yes | yes | PASS |
| Choose all found: the ids of the records on file the filters find | yes | yes | PASS |
| ...a user without the Delete right is refused | yes | yes | PASS |
| ...without a reason: refused | yes | yes | PASS |
| ...the two deleted at once (each with its reason), one not on file listed with why | yes | yes | PASS |
| ...the page says so when shown again | yes | yes | PASS |
| New member: the form names why it cannot be saved (the window of the boxes missing, on whichever tab) | yes | yes | PASS |
| ...a refusal of the server comes back in the window, with the box it is about (Member no.) | yes | yes | PASS |
| ...the window itself (app.js): the boxes missing on a hidden tab no longer stop the save without a word | yes | yes | PASS |

## v79 Loans: the Loan Releases report without deleted releases; Loan Release > Delete and its filters; Loan Purposes; Advance Interest; the Certificate of Time Deposit; incremental member search; Export to Excel; Display Account Details

| Check | Expected | Actual | Result |
|---|---|---|---|
| Member search: the names that begin with "bon" come first, up to the 30 asked for | yes | yes | PASS |
| ...the last name and the start of the first name, as words, find the member | yes | yes | PASS |
| New loan application: the co-makers search every member (data-combo-remote); the Purpose box has New and Edit | yes | yes | PASS |
| Loans > Setup > Loan Purposes opens, with Add purpose | yes | yes | PASS |
| New beside the Purpose box: added, the list sent back | yes | yes | PASS |
| ...the same name again: refused in words | yes | yes | PASS |
| Edit beside the Purpose box: renamed | yes | yes | PASS |
| Loan Release Form: Advance Interest among the deductions it can add | yes | yes | PASS |
| ...the plan: the interest of the first amortization, in Total Charges, taken from the net proceeds | yes | yes | PASS |
| Release Loan with Advance Interest: the loan has it, its proceeds are less by it, its voucher balanced | yes | yes | PASS |
| ...applied to the interest of the first amortization | yes | yes | PASS |
| Loan Release: the releases by loan product and member name, each with Delete | yes | yes | PASS |
| ...a name no release has: none listed | yes | yes | PASS |
| Delete: the release made in error is deleted (its voucher voided, the loan cancelled, the application waiting again) | yes | yes | PASS |
| ...no longer listed; a link shows the deleted releases | yes | yes | PASS |
| Reports > Loan Releases: the deleted release is not listed, and the report says so | yes | yes | PASS |
| Loan Accounts Center: Export to Excel next to Import Loans and in the toolbar | yes | yes | PASS |
| ...the file: an Excel workbook of every loan found | yes | yes | PASS |
| Member Center: Per account Share Capital with Display Account Details: the products of share capital as columns under one heading, with their total and the totals of the members found | yes | yes | PASS |
| ...without a Per account: the box cannot be ticked, nothing broken down | yes | yes | PASS |
| Time Deposit > Certificate: the design of the workbook (one SVG page, its fonts with the program, the coop mark) | yes | yes | PASS |

## v80 Installment invoices: the form, its terms in months with New and Edit, the downpayment received, the amortization schedule, the dues at Receive Payments and the POS, aging per amortization; New and Edit beside the Terms box

| Check | Expected | Actual | Result |
|---|---|---|---|
| Create Invoices: the Terms box has New and Edit (terms in days), no installment term on it | yes | yes | PASS |
| ...New: the term is added and sent back | yes | yes | PASS |
| ...Edit: renamed and changed | yes | yes | PASS |
| ...the same name again: refused in words | yes | yes | PASS |
| Customers > Create Installment Invoices: "New Invoice - Installment", numbered INS-, its Terms in months with New and Edit, the figures and View Amortization | yes | yes | PASS |
| ...its terms: 3, 6, 12 and 24 Months | yes | yes | PASS |
| ...New: 18 months, named "18 Months" by itself | yes | yes | PASS |
| ...Edit with 0 months: refused in words | yes | yes | PASS |
| ...the terms in days are not among them | yes | yes | PASS |
| ...a term in days cannot be changed from the installment Terms box | yes | yes | PASS |
| Preview: 60,000.00 less 12,000.00 = 48,000.00 in 12 monthly amortizations of 4,000.00 | yes | yes | PASS |
| ...Semi-Monthly: 24 amortizations of 2,000.00 | yes | yes | PASS |
| ...a downpayment of the whole amount: refused in words | yes | yes | PASS |
| Save: the installment invoice is numbered INS-, with its plan (12 monthly amortizations of 4,000.00 from the first due date, penalty 2% a month after 5 days) | yes | yes | PASS |
| ...its schedule: the downpayment and 12 amortizations | 13 | 13 | PASS |
| ...the last amortization due 12 months after the first; the invoice due then | 2027-12-17 | 2027-12-17 | PASS |
| ...the downpayment received as a Customer Payment of 12,000.00 applied to the invoice, both balanced | yes | yes | PASS |
| ...only the balance is left on the invoice: 48,000.00 | 48,000.00 | 48,000.00 | PASS |
| View: the installment card with its figures and its downpayment payment | yes | yes | PASS |
| ...opened from Create Invoices: sent to Create Installment Invoices | yes | yes | PASS |
| Amortization Schedule: the downpayment and the 12 amortizations, with Print, Export to Excel and Save as PDF | yes | yes | PASS |
| ...Export to Excel: a workbook | yes | yes | PASS |
| ...Save as PDF: a PDF | yes | yes | PASS |
| ...Print: the page to print | yes | yes | PASS |
| Customer Center: Installment invoice among the new forms of the customer | yes | yes | PASS |
| Create Installment Invoices: the list of installment invoices with their balance | yes | yes | PASS |
| Receive Payments: the invoice shows what is due on its amortizations | yes | yes | PASS |
| POS > customer payment: the amortizations due are sent with the balance | yes | yes | PASS |
| A/R Aging Detail: the invoice aged per amortization | yes | yes | PASS |
| Assess Finance Charges opens (the penalty of unpaid amortizations is assessed there) | yes | yes | PASS |
| ...a payment of 4,000.00 applied there pays the first amortization; the second is next | yes | yes | PASS |
| ...Receive Payments then shows the next amortization due | yes | yes | PASS |

## v81 Editing an installment invoice: the Tax of an item group line on all its items (ZR saves no tax, the amortizations follow); the downpayment edited again once its payment is deleted

| Check | Expected | Actual | Result |
|---|---|---|---|
| An installment invoice of the item group GRP-WFH at 41,488.00 + VAT12: 46,466.56, less 5,488.00 received, 12 of 3,414.88 (as on the workbook) | yes | yes | PASS |
| Edit: the downpayment is fixed while its payment is applied, named with its payment (no ", .") | yes | yes | PASS |
| Receive Payments: the downpayment payment deleted; the invoice lets go of it | yes | yes | PASS |
| ...Edit: the downpayment can be edited again: not paid, "Not received yet" chosen with its 5,488.00, the other ways offered | yes | yes | PASS |
| ...View: the downpayment "Not yet received", due now | yes | yes | PASS |
| ...saved with ZR (0%): no tax, 41,488.00 less 5,488.00 = 36,000.00 in 12 of 3,000.00 | yes | yes | PASS |
| ...every item of the group saved ZR | [2] | [2] | PASS |
| ...Edit again: the group line shows ZR | yes | yes | PASS |
| ...the downpayment received again (6,000.00): a new payment applied, fixed on the form again | yes | yes | PASS |

## v82 Loan Accounts Center: the Filter beside the title, Open Loans (not yet fully paid) and Closed Loans (fully paid, their ledgers still opened)

| Check | Expected | Actual | Result |
|---|---|---|---|
| beside the title: "Filter:" with Open Loans and Closed Loans, Open Loans chosen | yes | yes | PASS |
| ...the Status box of the Filter panel in three groups: Open loans (not yet fully paid), Closed loans (fully paid), Other | yes | yes | PASS |
| ...Open Loans lists the loans not yet fully paid, every one of them | [4,4,"yes"] | [4,4,"yes"] | PASS |
| a loan paid off at the counter (01-V65A-0000002): Fully paid, closed today, nothing left | yes | yes | PASS |
| ...no longer among the Open Loans | yes | yes | PASS |
| Closed Loans: chosen beside the title, the Filter panel closed, the fully paid loans only (2) | yes | yes | PASS |
| ...the loan paid off among them: "Fully paid" and the date it was closed, Current Balance 0.00 | yes | yes | PASS |
| ...no loan still open among them, none cancelled or written off | yes | yes | PASS |
| ...the toolbar: Collection only for an open loan; Ledger, Internal Ledger and View Schedule for any | yes | yes | PASS |
| ...searched as you type (the rows only): the loan found | yes | yes | PASS |
| Ledger of the closed loan: the Loan Ledger Form, the payoff, the principal balance 0.00 | yes | yes | PASS |
| ...Internal Ledger: nothing computed after the payoff, balances 0.00; View Schedule: every amortization | yes | yes | PASS |
| ...printed | yes | yes | PASS |
| the loan opened: its Loans button goes back to the Closed Loans | yes | yes | PASS |
| Print of the Closed Loans: "Closed loans (fully paid)", the loan listed | yes | yes | PASS |
| Export to Excel of the Closed Loans: the filter named, a Closed on column, the loan with the date it was closed | yes | yes | PASS |
| the Status box: Past due and Matured under Open Loans, Renewed and Fully paid under Closed Loans, the others under neither (the Filter panel open for each) | {"past_due":"open+panel","matured":"open+panel","renewed":"closed+panel","paid":"closed+panel","written_off":"-+panel"," | {"past_due":"open+panel","matured":"open+panel","renewed":"closed+panel","paid":"closed+panel","written_off":"-+panel","cancelled":"-+panel","all":"-+panel"} | PASS |
| ...Every loan: open, closed, written off and cancelled | 7 | 7 | PASS |
| ...a search finding nothing says so | yes | yes | PASS |

## Ledger integrity at the end

| Check | Expected | Actual | Result |
|---|---|---|---|
| trial balance: debits = credits | 0.00 | 0.00 | PASS |
| every document balances | 0 | 0 | PASS |
| no ledger document belongs to two water events | 0 | 0 | PASS |
| A/R control account = open water invoices (subledger) | 15,223.05 | 15,223.05 | PASS |
| water records open balance = A/R subledger for the accounts used | 15,223.05 | 15,223.05 | PASS |
