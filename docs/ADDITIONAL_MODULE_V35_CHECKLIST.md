# ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v35.xlsx (version 76): requirements checklist

This maps the request of the workbook (its notes and the box drawn on its screenshot) to the code that implements it and
the tests that exercised it.

Status: **Done** means built, reachable from the menu, and run in the tests and in a browser.

Version 76 has no migration; see `UPGRADE_v76.txt`.

## 1. What the workbook holds

| Where | What | Read as |
|---|---|---|
| Picture 1 | System Administration > User Accounts, the page of the user glennrt1 on the live site (`index.php?p=admin.users&a=edit&id=3`): Username, Full name, Email, Employee no., New password, Cooperative branch, Teller cash account; Roles, Inventory sites the user may work at (Main), POS terminals | the user configuration |
| Text box and rectangle drawn on picture 1 | "Default Class" over an empty box, in the column of the inventory sites, under "None ticked = all sites the roles allow." | a Default Class box there |
| Notes M35 to M39 (two arrows from them to the box) | "Claude, please add in the User configuration a "Default Class" for the User / When there is a selected class, every transaction the user will open, transact and save / will have the default class selected by the system, although the user can change the class / When selected every opening of Cash Voucher, Check Voucher, POS, Savings Transaction, Loan Collection, Loan Releases / Water Billing Transaction, Journal Voucher and other transaction will load the default class of the User" | every new transaction of the user starts on it; the user can change it |
| Note M41 | "If the default class is empty, then the system will not select a class on every transaction" | no Default Class: no class chosen by the program |
| Found in the program | Settings > Point of Sale already kept a "Default class" per user (`users.pos_default_class_id`), used only by the POS; the required Class boxes of the cooperative and water forms started on the class the user chose last in the session (`Classes::lastUsed`) | one Default Class per user, for every transaction; the last-used class no longer chosen |

## 2. Requests

| # | Request | What was done | Where | Evidence | Status |
|---|---|---|---|---|---|
| 1 | A "Default Class" in the user configuration | User Accounts, New user and the user's page: **Default Class** under the inventory sites (where it was drawn), the Class List and "No default class"; saved with the user (an inactive class is refused unless it is the one already set); the audit trail records it by name; the list of users shows each one's Default class | `modules/admin/users.php` (`user_default_class_ready`, the save, the box, the list), `assets/css/app.css` (`.user-def-class`) | e2e v76 (the box under the inventory sites; a user made with it; the audit trail; the user's page; the list; Settings shows the same); browser 1920, 1366, 768, 390 px | Done |
| 2 | Every transaction the user opens starts on it; the user can change it | `Classes::userDefault()` (the signed-in user's Default Class, active classes only) and `Classes::startOn($existing)` (the Default Class on a new transaction, nothing on a saved one). The required Class box (`Classes::requiredField`), the water Class box (`render_water_class_field`), Loan Collection and the waivers start on the Default Class; every optional Class box of a new transaction passes `Classes::startOn()`; the POS already started on it (`Pos::defaults`); the Consolidated Import starts its Class of the bill balances on it | `app/Classes.php`, `water/process/organizationUnitHelpers.php`, `modules/coop/loan_collection.php`, `modules/coop/loan_waivers.php`, the pages of banking, coa, customers, vendors, inventory, fa and txn, `app/ConsolidatedImport.php` | harness v76 (24 checks: the boxes, the water box, the cashier's bill, the POS, a changed class kept, a cleared optional class kept, a saved transaction, a memorized one, a class switched off or gone); e2e v76 (13 forms opened as the user: Cash Voucher, Check Voucher, Journal Voucher, Invoice, Receive Payments, Make Deposits, Savings Transaction, Official Receipt, Loan Collection, Collections (Cashier), One-Time, Recurring and Post Billing all on the Default Class; a journal entry saved with the class the user chose instead); browser (17 forms) | Done |
| 2a | Cash Voucher, Check Voucher, POS, Savings Transaction, Loan Collection, Loan Releases, Water Billing Transaction, Journal Voucher (named) | each one above: `banking/cash_voucher.php`, `txn/page.php` (Write Checks), `pos/register.php` with `Pos::defaults`, `coop/sav_transact.php`, `coop/loan_collection.php`, `coop/loan_release.php`, the water views, `coa/journal.php` | | e2e v76, browser | Done |
| 3 | No Default Class: no class chosen | `userDefault()` null: the optional boxes stay blank, the required boxes read "Choose a class" (no longer the class used last in the session), the water boxes the same | `app/Classes.php`, `water/process/organizationUnitHelpers.php`, `modules/coop/loan_collection.php` | harness v76 (the last class used is not taken); e2e v76 (the Default Class cleared: the 13 forms choose none); browser | Done |
| 3a | (a saved transaction) | A transaction opened again keeps the class it was saved with, none included | `Classes::startOn($t)` on the edit pages | harness v76; e2e v76 (a saved journal entry with no class: none) | Done |
| - | "Make sure to make the UI of ALL PAGES very modern and professional AND MOBILE RESPONSIVE" (standing) | The box in the page's own form style, under a dashed rule in the column of the inventory sites; one column on a phone (sites, Default Class, POS terminals) | `assets/css/app.css` | browser 1920, 1366, 768, 390 px: no page wider than the screen, no console error | Done |
| - | The manuals | User's Manual: User Accounts (the list's column, the Default Class field, a step, The Default Class with an example, the three pictures made again), Default site & class for POS transactions, Class List, POS Register, Loan Collection, Consolidated Import; the search index. Water Billing manual: Users, roles, page access and water settings, chapter 19 | `views/manual/chapters/*.html`, `views/manual/search.json`, `assets/manual/img/admin_users__*.jpg`, `water/resources/manuals/user_manual_content.json` | e2e v76 (the manual explains it) | Done |

## 3. Decisions

| # | Decision | Reason |
|---|---|---|
| D1 | The Default Class is kept in `users.pos_default_class_id`, the POS default class of a cashier that every database already has; Settings > Point of Sale and the user's page show and change the same value. | One Default Class per user, as the workbook asks, and no migration to run. A cashier who had a POS default class now has it for every transaction. |
| D2 | Only a new transaction starts on the Default Class; one opened again keeps its own class. | Opening a saved voucher must not change its class without the user doing it. |
| D3 | A transaction made from another document keeps that document's class first (estimate or sales order to invoice, purchase order to receipt, receipt to bill, credit memo to refund, memorized transaction with a class, the asset's default class on a disposal, the application's class on a restructured loan's release). | The document it comes from already says where it belongs. With no class there, the Default Class is used. |
| D4 | The required Class boxes no longer start on the class used last in the session. | "If the default class is empty, then the system will not select a class on every transaction." |
| D5 | On the POS, a cashier with no Default Class still gets the counter's class or the previous sale's class. | Those are settings of the counter and of the sale, kept as they were; the Default Class comes first when there is one. |
| D6 | Run Depreciation keeps "each asset's own default class" as its start. | Choosing a class there puts the whole entry under it and drops every asset's own class. |
| D7 | Settings > Point of Sale saves only the users on the page. | Before, a user added after the page was opened lost their default class when the page was saved; now they keep it. |
