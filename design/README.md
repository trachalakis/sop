# Design — all screens of the restaurant app (canvas version 125, 2 Nov 2026)

This folder is the design spec. Each `.dc.html` file is one screen: HTML with inline CSS
(the look) plus a `<script type="text/x-dc">` class at the bottom (state, sample data,
behaviour). The files need the design canvas runtime to run as-is — treat them as a
specification to rebuild from, not as code to ship.

## How to read a screen file
- `{{name}}` — a value returned by `renderVals()` (text, colour, width…)
- `<sc-if value="{{flag}}">…</sc-if>` — rendered only when the flag is true
- `<sc-for list="{{items}}" as="x">…</sc-for>` — repeated per item
- `onClick="{{ handler }}"`, `onChange="{{ handler }}"` — handlers from `renderVals()` (they receive the DOM event)
- `renderVals()` is the view-model: everything the markup needs, computed from `this.state` and the sample data in the constructor. The sample data shows the shape of every record.
- Files ending in `Web.dc.html` are the web/tablet layout (1280×820); others are phone (390×844). Phone and web pairs share the same logic script.
- `canvas.json` lists every board with its title, size and the page (mini app) it belongs to.

## Structure
| Folder | Mini app | What it covers |
|---|---|---|
| `01-sign-in-and-home` | Sign-in & home | Email + password sign-in, 6-digit email code for managers, lock screen with PIN, home with the day's metrics, the attention list and the mini-app tiles the role allows |
| `02-orders-app` | Orders app | Tables, table detail, change / cancel / move items, menu → options → review, take payment (per guest, whole table, even split), print bill |
| `08-back-office` | Back office | Menus, Recipes, Supplies & suppliers, Floor & tables, Staff & roles, Printers, Print queue, Reports, Languages |
| `03-reservations-app` | Reservations app | Timeline (x = time, y = tables) on web, the day as a list on the phone, new-reservation form with table assignment and clash check |
| `06-shopping-app` | Shopping app | Shopping lists per date, supplies grouped by preferred supplier, delivery-day checks, send and thermal print |
| `07-employee-apps` | Employee apps | My hours (one button to start and end a shift, hours and pay per month) and My orders (staff menu at staff prices, month by month) |
| `04-take-away-app` | Take-away app | Numbered orders that fire the moment they are placed, options & extras, unpaid orders only on the home list, one "mark as paid" with confirmation |
| `05-delivery-app` | Delivery app | Same ordering as take-away plus the name, telephone and address per order; paid / not paid only; the driver collects what is owed |

## Screens (38)
| File | Screen | Size |
|---|---|---|
| `01-sign-in-and-home/Home.dc.html` | 0 · Sign in → lock & PIN → home with today's metrics — Phone | 390×844 |
| `01-sign-in-and-home/HomeWeb.dc.html` | 0 · Home — today's metrics, attention list, mini apps — Web / tablet | 1280×820 |
| `02-orders-app/Main.dc.html` | 1 · Tables — Phone (iOS / Android) | 390×844 |
| `02-orders-app/TablesWeb.dc.html` | 1 + 2 · Tables with table detail — Web / tablet | 1280×820 |
| `02-orders-app/TableDetail.dc.html` | 2 · Table detail — Phone (full scroll) | 390×1580 |
| `02-orders-app/ChangeItem.dc.html` | 2b · Change, cancel or move an item — Phone | 390×844 |
| `02-orders-app/ChangeItemWeb.dc.html` | 2b · Change, cancel or move an item — Web / tablet | 1280×820 |
| `02-orders-app/MoveTable.dc.html` | 2c · Move table popup — opens from the table name (phone) | 390×844 |
| `02-orders-app/MoveTableWeb.dc.html` | 2c · Move table popup — opens from the table name (web) | 1280×820 |
| `02-orders-app/MenuA.dc.html` | 3 · Menu → options → review — working flow (phone) | 390×844 |
| `02-orders-app/ItemOptions.dc.html` | 3b · Item options — close-up reference (phone) | 390×844 |
| `02-orders-app/Review.dc.html` | 4 · Review — same flow, opened on review (phone) | 390×844 |
| `02-orders-app/MenuWeb.dc.html` | 3 + 4 · Menu with live review panel — Web / tablet | 1280×820 |
| `02-orders-app/ItemOptionsWeb.dc.html` | 3b · Item options — close-up reference (web) | 1280×820 |
| `02-orders-app/Payment.dc.html` | 5 · Take payment — by guest, whole table or even split (phone) | 390×844 |
| `02-orders-app/PaymentWeb.dc.html` | 5 · Take payment — Web / tablet | 1280×820 |
| `02-orders-app/PrintBill.dc.html` | 6 · Print bill — one ticket or per guest (phone) | 390×844 |
| `02-orders-app/PrintBillWeb.dc.html` | 6 · Print bill — Web / tablet | 1280×820 |
| `08-back-office/BOMenu.dc.html` | B1 · Menus — categories, items, options, multiple menus (laptop) | 1280×820 |
| `08-back-office/BOPrinters.dc.html` | B2 · Printers — devices, routing, tickets & bills (laptop) | 1280×820 |
| `08-back-office/BOReports.dc.html` | B3 · Reports — sales, payments, categories, waiters, cancellations (laptop) | 1280×820 |
| `08-back-office/BOTables.dc.html` | B4 · Floor & tables — areas, table list and floor plan (laptop) | 1280×820 |
| `08-back-office/BOStaff.dc.html` | B5 · Staff — people, PINs, roles & permissions (laptop) | 1280×820 |
| `03-reservations-app/ReservationsWeb.dc.html` | R1 · Reservations — timeline (x = time, y = tables), list, booking drawer — Web / tablet | 1280×820 |
| `03-reservations-app/Reservations.dc.html` | R2 · Reservations — the day as a list (phone) | 390×844 |
| `03-reservations-app/Reservation.dc.html` | R3 · New reservation — form (phone) | 390×844 |
| `08-back-office/BOLanguages.dc.html` | B6 · Languages — available languages, where they apply, fallback rules (laptop) | 1280×820 |
| `08-back-office/BOSupplies.dc.html` | B7 · Supplies — categories, supplies, preferred & back-up suppliers (laptop) | 1280×820 |
| `06-shopping-app/Shopping.dc.html` | S1 · Shopping lists → list → add supplies — Phone | 390×844 |
| `06-shopping-app/ShoppingWeb.dc.html` | S1 · Shopping lists — pick supplies, grouped by supplier, send — Web / tablet | 1280×820 |
| `08-back-office/BORecipes.dc.html` | B8 · Recipes — dishes & preparations, ingredients from supplies, cost & food cost (laptop) | 1280×820 |
| `08-back-office/BOPrintQueue.dc.html` | B9 · Print queue — every ticket queued, pending by default, auto-update can be paused (laptop) | 1280×820 |
| `07-employee-apps/Hours.dc.html` | H1 · My hours — start/end shift, hours and pay per month (phone) | 390×844 |
| `07-employee-apps/StaffOrders.dc.html` | H2 · My orders — staff menu at staff prices, month by month (phone) | 390×844 |
| `04-take-away-app/Takeaway.dc.html` | T1 · Take-away — orders to pay, new order in two steps (phone) | 390×844 |
| `04-take-away-app/TakeawayWeb.dc.html` | T2 · Take-away — orders to pay, menu and order side by side (tablet / web) | 1280×820 |
| `05-delivery-app/Delivery.dc.html` | D1 · Delivery — orders out, new order with name, telephone, address (phone) | 390×844 |
| `05-delivery-app/DeliveryWeb.dc.html` | D2 · Delivery — orders out, menu and delivery details side by side (tablet / web) | 1280×820 |

## Design tokens
| Token | Value |
|---|---|
| Accent | `#1E6B4E` · dark `#14503A` · light bg `#E8F0EC` |
| Background | `#F5F4F0` · cards `#FFFFFF` · back-office sidebar `#17191C` / active `#2C2F33` |
| Text | `#17191C` · secondary `#5B5E63` / `#3E4146` · muted `#8A8C8F` |
| Borders | `#E3E1DA` · inputs `#D9D7D0` / `#C9C7C0` · dividers `#ECEAE4` · chips `#F0EEE8` |
| Amber (seated / arrived / pending) | `#F2C46B` · text `#6E4206` · bg `#FCEFD9` |
| Red (attention / error / failed) | `#B4412C` · bg `#F6E3DF` · text `#7E2A1B` |
| Blue (part paid / info / printing) | bg `#E5ECF6` · text `#1F3E66` |
| Purple (on hold / preparation) | bg `#F1EDF9` · text `#4A3478` |
| Guest tab colours | `#1F4E8C` `#C2641B` `#4A3478` `#0E7C7B` `#9C3D24` `#5B5E63` |
| Charts | card `#2a78d6` · cash `#eb6834` · other `#1baf7a` |
| Fonts | Bricolage Grotesque (titles, big numbers) · DM Sans (UI) · DM Mono (thermal tickets) |
| Radii | cards 16px · buttons 10–14px · chips pill |
| Touch targets | ≥ 44px on phone |

## Mini apps and who can open them
Access is per role, set in Back office → Staff → Roles & permissions, and the home screen
shows only the tiles the signed-in role allows.

| Mini app | Owner | Manager | Waiter | Bar / kitchen |
|---|---|---|---|---|
| Orders | ✓ | ✓ | ✓ | |
| Reservations | ✓ | ✓ | | |
| Take-away | ✓ | ✓ | ✓ | |
| Delivery | ✓ | ✓ | ✓ | |
| Shopping | ✓ | ✓ | | ✓ |
| Kitchen & bar tickets | ✓ | ✓ | | ✓ |
| My hours | ✓ | ✓ | ✓ | ✓ |
| My orders (staff menu) | ✓ | ✓ | ✓ | ✓ |
| Back office | ✓ | ✓ | | |

## Domain rules captured in the screens
- Sign-in: email + password for everyone; managers and the owner confirm a 6-digit code emailed to them on a new device; the 4-digit PIN only unlocks an already signed-in device and approves blocked actions (manager override). PINs are unique per person.
- Menus are independent per menu (À la carte, Take-away, Delivery), with copying of sections and items between them. Categories carry default option groups, default printers, translations and their order. Items: name and description per language, price per item or per kg, active, in stock, printers override, options and extras, position within the category (arrows).
- Orders: items split per guest tab (A, B, …); hold and fire; a cancellation after sending needs a reason; move items or a whole table; partial payments; bills per guest or for the whole table.
- Take-away: no table, no guest count, no tabs — an order fires to the kitchen as it is placed. Numbers start at 1 each day. Either paid at once, or a ticket prints with the number and the order stays on the home list until someone marks it paid (with a confirmation step).
- Delivery: the same ordering, plus name, telephone and address with every order. Status is only paid or not paid; the list holds what the driver still has to collect, and the ticket prints COLLECT €X.
- Printing: every ticket becomes a print job (Back office → Print queue), pending by default, with the assigned printer, status and creation time; failed jobs can be retried or sent to another printer, and auto-update can be paused — which freezes the list, not the printing.
- Recipes: dishes and preparations; ingredients are supplies (g/ml/pc, converted from how they are bought) or other preparations; cost per portion and food-cost % against the menu price.
- Supplies have a category, a preferred supplier and back-up suppliers; shopping lists are per date, grouped by preferred supplier, with delivery-day checks, and print to a thermal printer.
- Hours: one button starts and ends a shift; the month view totals hours and pay, and flags corrected entries.
- Languages: the available languages are defined in the back office (staff side and guest side separately), with a default, fallback rules, and the language used for bills and kitchen tickets.
