# ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v34.xlsx (version 75): requirements checklist

This maps the request of the workbook (its note and the label drawn on its screenshot) to the code that implements it and
the tests that exercised it.

Status: **Done** means built, reachable from the menu, and run in the tests and in a browser.

Version 75 has no migration; see `UPGRADE_v75.txt`.

## 1. What the workbook holds

| Where | What | Read as |
|---|---|---|
| Picture 1 | Teller > Water Bill Collection > Collections (Cashier) (`water/views/water_bills_collection.php`) on the live site, the account "Aballe, Necifora" chosen: the header "Receivables for Aballe, Necifora" with "Account ID: 9" at the right, three water bills of the former system, the Payment Receipt panel | the cashier's page of one water-service account |
| Text box drawn on picture 1 | "Water Account No.: " in bold blue, placed on the header row right after the member's name, before "Account ID: 9" | the account number shown there |
| Note, cell O36 (an arrow from it to the text box) | "Claude, please display the "Water Account No." being paid" | the Water Account No. of the water-service account under collection |
| Found on file 10 (a copy of ByteMe with the file saved) | Aballe, Necifora has nine water-service accounts (11137, 11138, 11447, 11741, 21236, 21237, 31271, 31585, 31757); the search listed nine lines "Aballe, Necifora / Account ID: 8 ... 16" with no account number | the cashier could not tell which account was being paid |

## 2. Requests

| # | Request | What was done | Where | Evidence | Status |
|---|---|---|---|---|---|
| 1 | Display the Water Account No. being paid | The header of the receivables: "Receivables for *name*", then **Water Account No.: *number*** (the number in the monospace figures of the page), the account ID kept at the right; "none" for an account with no account number. The same when the page opens on an account from a link (`member_id`), after a payment and after a bill made with Bill this member now. On a phone the Water Account No. is on its own line under the name | `water/views/water_bills_collection.php` (the header, `selectMember`, `currentAccount`, the preselected account's query, the CSS `.rcv-acctno`) | e2e v75 (the page opened on account E73-W012: the header's element and the account's number); browser (account 11138 of Aballe, Necifora at 1920, 1366, 768 and 390 px: on the header row at 1920 and 768, under the name at 1366 and on a phone; a payment made, the header the same after it; an account with no number: "none") | Done |
| 1a | (so the account can be chosen) | The search lists each water-service account with **Water Account No.: *number* \| Account ID: *id* \| Open Items: *n***; the search endpoint returns the account number; the box says "Search member name, water account no. or account ID..." (the search found account numbers before; now it says so) | `water/process/searchAllReceivables.php` (`account_number`); `water/views/water_bills_collection.php` (the list) | e2e v75 (the member of two water-service accounts of one name: both, each with its number; by the number: that account alone; for the cashier too); browser (the nine accounts of Aballe, Necifora, each with its number) | Done |
| 1b | (the same account named the same way) | The window of Bill this member now: "for *name* (Water Account No. *number*)" and "Water Account No. *number*, Account ID *id*" under the name (before: the account ID, then "account no." once loaded) | `water/common/collection-billing.js` (`acctLine`, `acctShort`) | e2e v75 (the script); browser (One-Time Billing for Aballe, Sarah, 11016) | Done |
| 1c | (the manual) | Water Billing manual: Collect a full or partial customer payment (search by Water Account No., check the Water Account No. being paid), Bill a member at the cashier and chapter 13, Unified collection workflow and Billing the member under collection | `water/resources/manuals/user_manual_content.json` | e2e v75 (the Help Center shows it) | Done |
| - | "Make sure to make the UI of ALL PAGES very modern and professional AND MOBILE RESPONSIVE" (standing) | The Water Account No. in the page's palette and type: a plain label and the number, no badge; wraps under the name when the column is narrow; its own line on a phone; the Account ID never broken over two lines | `water/views/water_bills_collection.php` | browser 1920, 1366, 768 and 390 px: no page wider than the screen, no console error | Done |

## 3. Decisions

| # | Decision | Reason |
|---|---|---|
| D1 | The Water Account No. is added where it was drawn (after the name) and the account ID stays at the right. | The account ID is what the other water pages and links use; the cashier now reads the number the member knows. |
| D2 | The search lists show the Water Account No. too. | The account being paid is chosen there: a member with several water-service accounts was listed under one name with only the IDs. |
| D3 | The receipt is not changed. | It already prints the account number (Account # on the printed receipt, Acct: on the receipt shown after the payment). |
