# Consolidated Import, file 10 as it is (version 73): requirements checklist

This maps the request of version 73 to the code that implements it and the tests that exercised it. The request came
in the conversation of 8 December 2026 with `consolidated_import_rows_under_the_member_10.xlsx` and a screenshot of the
Consolidated Import of the company ByteMe (12,820 lines in red): "What is wrong with this?? Never ever change the excel,
if u have something to change, its in the system to successfully import this consolidated import rows". One question
was asked and answered: where ByteMe's products come from ("Copy from TEST 2").

Status: **Done** means built, reachable from the menu, and run in the tests and in a browser.

Version 73 has no migration: the tables are as in version 72; see `UPGRADE_v73.txt`.

## 1. What was wrong (file 10 checked on a new company made as ByteMe is)

| Lines in red | Cause | Fixed by |
|---:|---|---|
| 8,417 | ByteMe has no savings products 1, 3, 4, 6, no time deposit product 19, no loan products 2 to 28: a company the platform sets up never gets products or classes | R1 (said once above the lines), R2 (copied from TEST 2) |
| 3,752 | member type "Associate" (three member types begin with it) | R3 |
| 568 | 351 members with two to fourteen water accounts: only the first was read, the bills of the others fell on it, two on one date | R6 |
| 83 | institutions (Associate - Institutional) with no first name | R4 |
| 8 | a member's second line of one savings product | R9 |
| 8 | 7 loans and 1 time deposit with their own cut-off dates (12/02 to 12/05/2026) after the page's (11/30/2026) | R8 |
| 1 | Salacut, Vicenta Maria Lourdes: member 103348 (Regular) and 104016 (Associate), one name and date of birth | R5 |
| above | "Set up the classes first": no class in ByteMe; the file's Class column (MAIN, CREDIT) not read | R7 |
| at saving | a member with no member no. drew the next number, the number of a member saved later | R5 |

## 2. Requests

| # | What was done | Where | Evidence | Status |
|---|---|---|---|---|
| R1 | The product codes of the file that are not set up are said once above the lines, with their lines ("Savings & Deposit Products has no savings product 1, 3, 4 or 6 (7,752 savings lines); ...: set them up first ..., or have the Super Admin copy them from another company"). | `ConsolidatedImport::general`, `missingProducts` | harness `cases_v73.php`; browser (ByteMe before the copy) | Done |
| R2 | Platform > Company > Products and classes: "Copy from" another company, "Show what is copied" (classes by name; savings, share capital and time deposit products with their rates, loan products with their rates and charges, loan charges with their ranges, by code; the GL accounts they need that the company lacks), "Copy into ...". Nothing the company has is changed; GL accounts and member types matched by code, passbook types and member segments by name; a GL account it lacks copied under its parent. Audit trail of the company and platform audit log. | `app/SetupCopy.php` (new), `modules/platform/company.php`, `assets/css/app.css` | platform test (13 checks: the plan, the copy, the codes kept, the rates, charges and their ranges, the savings product a charge credits, member types by code, the company's own product left, a GL account copied with its parent, copied again: nothing); browser (the card at 1366, 768 and 390 px, the copy into ByteMe) | Done |
| R3 | "Associate" is the individual type for a person, the institutional one for a member with no first name, with a note; Import Members still asks. | `CsvImports::memberType`, `checkMember` (`asFormerSystem`), `ConsolidatedImport::checkGroupNow` | harness `cases_v73.php`, `cases_v70.php` (Import Members unchanged); e2e v73 | Done |
| R4 | An institution needs no first name (nor middle name): saved as an institutional member named by its last name. | `CsvImports::institutionRow`, `fullNameOf`, `postMembers` | harness, e2e v73 | Done |
| R5 | Two members of one name and date of birth, each with a member no. of the former system, both imported (a note; `allow_duplicate` on saving). A member with no member no. gets the next number no member of the file has (the numbering moved past the file's highest number of its form). | `CsvImports::checkMember`, `postMembers`; `ConsolidatedImport::checkGroupNow`, `freeMemberNo`, `saveMembers` | harness `cases_v73.php`, `cases_v56.php` and `cases_v70.php` changed to the note; file 10 saved (Abrigana, Avelino 105334; Agosto, Arlene keeps 100028) | Done |
| R6 | A member with several water accounts: a row under the member naming another account no. keeps it on the member (`_more_water`) and its bills' account (`bill_account_no`, a column of the bill lines); each account checked (not another member's in the file), recorded, each bill posted to its own. | `ConsolidatedImport::build`, `checkGroupNow`, `moreWater`, `saveMembers`, `fields`, `columns` | harness `cases_v73.php`; e2e v73; file 10: 3,535 accounts, member 104117 with 11264 and 11380 | Done |
| R7 | The Class column: each line keeps its row's class (else the member row's); its journal entry is posted under it (savings, time deposits, loans by `CoopLedger::withClass`, bills by `_class_id`); a class not on Class List added on saving (said once above Save); the page's class needed only for bills with none. | `ConsolidatedImport` (`fields`, `build`, `notices`, `general`, `saveMembers`, `byClass`), `bbu_post` (`_class_id`), `assets/js/consolidated_import.js` (the notices) | harness `cases_v73.php`; e2e v73; file 10: the savings, time deposits, loans and bills on MAIN and CREDIT as the file has them | Done |
| R8 | A cut-off date of the file later than the page's is taken with a note; a bill dated after its cut-off (the member's, else the page's) in red; a time deposit deposited after its own cut-off date in red. | `ConsolidatedImport::checkGroupNow`, `tdRow` | harness `cases_v72.php` (the cut-off test changed); e2e v72 | Done |
| R9 | A member's second line of one savings product with no account no. is a second account (the next account no.); Import Savings still asks for the account no. | `CsvImports::checkSavings`, `postSavings` | harness `cases_v73.php`; file 10: the 8 lines | Done |
| R10 | A second water bill of an account on one date is another bill, in its own billing period FORMER-<date>-2. | `bbu_former_code`, `bbu_check`, `bbu_former_period`, `bbu_post` | harness `cases_v72.php` (changed: three bills, the third in FORMER-<date>-2); e2e v73; file 10: account 71804 | Done |
| - | The UI of all pages modern, professional and mobile responsive (standing) | the Products and classes card, the notices above Save, the bill lines' water account and the lines' class | browser at 1366, 768 and 390 px: no page wider than the screen, no console error | Done |

## 3. Decisions

| # | Decision | Reason |
|---|---|---|
| D1 | The products come from another company of the platform (the user's answer "Copy from TEST 2"), not from the file: the file names only codes, not the products' GL accounts, rates or rules. | The user's choice; a product made up from a code would post balances to accounts nobody chose. |
| D2 | The copy adds only what the company lacks (by code; classes by name) and changes nothing it has. | A company may have made some products itself. |
| D3 | "Associate" and the institution without a first name are taken so only in the Consolidated Import; Import Members keeps asking (version 70's message). | The request is for the Consolidated Import; version 70 made Import Members ask on purpose. |
| D4 | Two members of one name and date of birth are both imported only when each line has a member no. of the former system; otherwise still in red. | The former system has them as two members (file 10: a Regular and an Associate); without numbers, a second line is more likely the same person twice. |
| D5 | A line's own cut-off date later than the page's is taken (a note), reversing version 72's red line for it; a bill dated after its cut-off and a time deposit deposited after its own cut-off date stay in red. | File 10 dates 8 lines after 11/30/2026 on purpose (its Changes sheet: "Deposited after the 11/30 cut-off"), and the Excel is not to be changed. |
| D6 | The water_meter_no column is left out. | This program keeps no meter no. on a water account; adding one needs a database change and a place on Water Service Accounts. |
