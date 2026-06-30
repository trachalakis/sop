# Past Order: Thermal Print & PDF Export — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let admin staff reprint a past order's receipt to a thermal printer and export it to PDF from the order-view page, producing a receipt identical to the live customer receipt.

**Architecture:** Extract the existing inline canvas/ePOS receipt logic from `orders_app/print_order_receipt.twig` into a reusable global JS module (`ReceiptBuilder`). Reuse it from a new Vue controller on the admin order-view page that fetches order/printers/languages via the existing GraphQL queries, queues thermal jobs through the existing `/admin/print-jobs/create` endpoint, and builds PDFs client-side with jsPDF from the same canvas. No backend, route, or DB changes.

**Tech Stack:** PHP 8 / Slim 4 / Twig 3 (server), Vue 3 + axios + lodash + epson ePOS SDK + jsPDF (client, vendored locally under `public/assets/js/`), Bootstrap 5.

> **Note on testing:** This repo has **no automated test suite and no build step** (see `CLAUDE.md`). Each task therefore ends with an explicit **manual verification** via the DDEV-served app (`https://sop.ddev.site`) and a commit. Follow the verification steps exactly; they are the substitute for unit tests.

---

## File Structure

- **Create:** `public/assets/js/jspdf.umd.min.js` — vendored jsPDF UMD build (PDF generation).
- **Create:** `public/assets/js/receipt-builder.js` — shared global `ReceiptBuilder` module: pricing/grouping helpers, canvas drawing, and ePOS XML conversion. Single source of truth for receipt layout.
- **Modify:** `src/templates/orders_app/print_order_receipt.twig` — replace inline canvas/ePOS logic with calls into `ReceiptBuilder` (behavior-preserving refactor).
- **Modify:** `src/templates/admin/view_order.twig` — add print/PDF toolbar + a Vue controller that reuses `ReceiptBuilder`; remove the stray leftover `v-for` markup.

No PHP files change. `CreatePrintJob`, `Sdp`, `ViewOrder`, and the `order` GraphQL query are reused unchanged.

---

## Reference: the current inline logic

The logic to extract currently lives in `src/templates/orders_app/print_order_receipt.twig`:
- Constants + drawing helpers (`W`, `PAD`, `INDENT`, `y`, `centerText`, `leftText`, `rightText`, `separator`, `addImage`) — lines ~228–272.
- Vue methods to move/delegate: `groupedOrderEntries`, `getHm`, `calculateOrderEntryPrice`, `familyOrderEntries`, `getTranslation`, `buildReceiptXml` — lines ~386–533.
- The `<canvas width="576" height="5000" class="d-none">` element — line ~209.

Globals available on both pages (loaded via `<script>` before the controller): `epson` (from `epos-2.24.0.js`), `i18n`/`_`/`Vue`/`axios` (from `translations.js`, `lodash.min.js`, `vue.global.prod.js`, `axios.min.js`).

---

## Task 1: Vendor jsPDF locally

**Files:**
- Create: `public/assets/js/jspdf.umd.min.js`

- [ ] **Step 1: Download the jsPDF UMD build into the assets folder**

Run:
```bash
curl -fsSL https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js \
  -o public/assets/js/jspdf.umd.min.js
```

- [ ] **Step 2: Verify the file downloaded and is the UMD build**

Run:
```bash
ls -la public/assets/js/jspdf.umd.min.js && head -c 200 public/assets/js/jspdf.umd.min.js
```
Expected: a non-empty file (~350 KB) whose contents reference `jspdf` and the UMD factory (`global.jspdf`). If the file is tiny or contains HTML (an error page), the download failed — retry or fetch a known-good jsPDF 2.x UMD build.

- [ ] **Step 3: Commit**

```bash
git add public/assets/js/jspdf.umd.min.js
git commit -m "Vendor jsPDF UMD build for client-side PDF export"
```

---

## Task 2: Create the shared `ReceiptBuilder` module

**Files:**
- Create: `public/assets/js/receipt-builder.js`

This module is a single global object. It owns receipt layout end-to-end: pricing math, family grouping, canvas drawing, and ePOS XML conversion. It references the globals `epson` and `i18n` (loaded before it). The logo image and the active language are passed in by the caller.

- [ ] **Step 1: Write the module**

Create `public/assets/js/receipt-builder.js` with exactly this content:

```javascript
/**
 * Shared receipt renderer used by both the orders-app live print page and the
 * admin order-view reprint/PDF feature. Single source of truth for receipt
 * layout so the two call sites can never drift.
 *
 * Depends on globals: `epson` (epos SDK), `i18n` (translations), `_` (lodash).
 */
(function (global) {
    const W = 576;   // thermal receipt width in px
    const PAD = 3;

    // --- pricing / grouping -------------------------------------------------

    function calculateOrderEntryPrice(orderEntry) {
        let price = orderEntry.menuItemPrice;
        const weight = orderEntry.weight;

        if (orderEntry.quantity <= 0) {
            return 0;
        }
        if (weight > 0) {
            if (weight < 1000) {
                price -= (price * ((1000 - weight) / 1000));
            } else {
                price += price * ((weight - 1000) / 1000);
            }
        }
        _.each(orderEntry.orderEntryExtras, extra => { price += extra.price; });
        return _.round((price * orderEntry.quantity) - orderEntry.discount, 1);
    }

    function collectOrderEntries(order) {
        const all = [];
        _.each(order.orderEntryGroups, group => {
            _.each(group.orderEntries, entry => { all.push(entry); });
        });
        return all;
    }

    function orderFamilies(order) {
        return _.uniq(_.map(collectOrderEntries(order), 'family'));
    }

    function familyOrderEntries(allEntries, family) {
        return _.filter(allEntries, entry => family == entry.family);
    }

    function getTranslation(object, isoCode) {
        return _.find(object.translations, t => t.language == isoCode);
    }

    function groupedOrderEntries(orderEntries) {
        const entries = [];
        _.each(orderEntries, orderEntry => {
            if (orderEntry.quantity > 0 && orderEntry.menuItemPrice > 0) {
                const existing = _.find(entries, e => e.id == orderEntry.menuItem.id);
                if (_.isUndefined(existing)) {
                    entries.push({
                        id: orderEntry.menuItem.id,
                        menuItem: orderEntry.menuItem,
                        quantity: orderEntry.quantity,
                        price: calculateOrderEntryPrice(orderEntry),
                    });
                } else {
                    existing.quantity += orderEntry.quantity;
                    existing.price += calculateOrderEntryPrice(orderEntry);
                }
            }
        });
        return entries;
    }

    function getHm() {
        const today = new Date();
        const mm = today.getMinutes() < 10 ? '0' + today.getMinutes() : today.getMinutes();
        return `${today.getHours()}:${mm}\n`;
    }

    // --- canvas drawing (per-call cursor state) -----------------------------

    function makeDrawer(ctx) {
        const state = { y: 0 };
        return {
            center(text, fontSize, bold = false) {
                ctx.font = `${bold ? 'bold ' : ''}${fontSize}px monospace`;
                ctx.textAlign = 'center';
                state.y += fontSize;
                ctx.fillText(text, W / 2, state.y);
                state.y += 8;
            },
            left(text, fontSize, bold = false, indent = 0) {
                ctx.font = `${bold ? 'bold ' : ''}${fontSize}px monospace`;
                ctx.textAlign = 'left';
                state.y += fontSize;
                ctx.fillText(text, PAD + indent, state.y);
                state.y += 8;
            },
            right(text, fontSize, bold = false, indent = 0) {
                ctx.font = `${bold ? 'bold ' : ''}${fontSize}px monospace`;
                ctx.textAlign = 'right';
                state.y += fontSize;
                ctx.fillText(text, W - PAD - indent, state.y);
                state.y += 8;
            },
            separator() {
                state.y += 8;
                ctx.lineWidth = 2;
                ctx.beginPath();
                ctx.moveTo(0, state.y);
                ctx.lineTo(W, state.y);
                ctx.stroke();
                state.y += 12;
            },
            image(img, imgWidth, imgHeight, centered = true) {
                const x = centered ? (W - imgWidth) / 2 : PAD;
                ctx.drawImage(img, x, state.y, imgWidth, imgHeight);
                state.y += imgHeight + 8;
            },
            gap(px) { state.y += px; },
            height() { return state.y; },
        };
    }

    /**
     * Draws the full receipt for one family onto `ctx` and returns the used
     * pixel height. `opts`: { order, family, language, hasManyFamilies, img }.
     */
    function buildReceiptCanvas(ctx, opts) {
        const { order, family, language, hasManyFamilies, img } = opts;

        ctx.clearRect(0, 0, W, 5000);
        ctx.fillStyle = 'white';
        ctx.fillRect(0, 0, W, 5000);
        ctx.fillStyle = 'black';

        const d = makeDrawer(ctx);

        const familyBlock = hasManyFamilies ? family + '/' : '';
        d.center(order.table.name + '/' + familyBlock + getHm(), 18);
        d.gap(16);

        d.image(img, 500, 148, true);
        d.gap(16);
        d.separator();

        const entries = familyOrderEntries(collectOrderEntries(order), family);
        const grouped = groupedOrderEntries(entries);
        const familyTotal = _.round(_.sum(_.map(grouped, 'price')), 1);

        _.each(grouped, orderEntry => {
            const quantity = orderEntry.quantity;
            let name = getTranslation(orderEntry.menuItem, language.isoCode).name;
            let menuItemBlock = `${quantity} x ${name}`;
            if (menuItemBlock.length >= 31) {
                name = name.substring(0, name.indexOf('/') - (quantity.toString().length - 1));
                menuItemBlock = `${quantity} x ${name}`;
            }
            const priceBlock = '€' + orderEntry.price;
            let dotsBlock = '';
            if ((menuItemBlock.length + priceBlock.length) <= 31) {
                dotsBlock = '.'.repeat(31 - (menuItemBlock.length + priceBlock.length));
            }
            d.left(`${menuItemBlock}${dotsBlock}${priceBlock}\n`, 30, true);
        });

        d.separator();
        d.right(_.replace(i18n._("Total %s€\n", language.isoCode), '%s', familyTotal), 32, false);
        d.gap(48);
        d.center(i18n._("Thank you!", language.isoCode), 44);
        d.gap(16);
        if (language.isoCode == 'en') {
            d.center('Tips not required but greatly appreciated.', 20);
        }

        return d.height();
    }

    /** Wraps the current canvas image into an ePOS print payload. */
    function canvasToEposXml(ctx, height) {
        const ePOSBuilder = new epson.ePOSBuilder();
        ePOSBuilder.addImage(ctx, 0, 0, W, height, ePOSBuilder.COLOR_1, ePOSBuilder.MODE_MONO);
        ePOSBuilder.addFeedLine(3);
        ePOSBuilder.addCut(ePOSBuilder.CUT_FEED);
        return ePOSBuilder.toString();
    }

    global.ReceiptBuilder = {
        W,
        calculateOrderEntryPrice,
        collectOrderEntries,
        orderFamilies,
        familyOrderEntries,
        getTranslation,
        groupedOrderEntries,
        buildReceiptCanvas,
        canvasToEposXml,
    };
})(window);
```

- [ ] **Step 2: Syntax-check the file**

Run:
```bash
node --check public/assets/js/receipt-builder.js
```
Expected: no output, exit code 0 (file parses). If `node` is unavailable, open the page in Task 3 and confirm the browser console shows no parse error for `receipt-builder.js`.

- [ ] **Step 3: Commit**

```bash
git add public/assets/js/receipt-builder.js
git commit -m "Add shared ReceiptBuilder module for receipt rendering"
```

---

## Task 3: Refactor orders-app print page to use `ReceiptBuilder`

This is a **behavior-preserving** refactor. The live receipt must look exactly the same before and after.

**Files:**
- Modify: `src/templates/orders_app/print_order_receipt.twig`

- [ ] **Step 1: Load the module on the page**

In the `{% block javascript %}` section, find the existing script includes (after `epos-2.24.0.js` and `translations.js`, around line 217–218):

```html
	<script src="/assets/js/epos-2.24.0.js"></script>
	<script src="/assets/js/translations.js"></script>
```

Add the module include immediately after them:

```html
	<script src="/assets/js/epos-2.24.0.js"></script>
	<script src="/assets/js/translations.js"></script>
	<script src="/assets/js/receipt-builder.js"></script>
```

- [ ] **Step 2: Delete the now-duplicated inline drawing helpers**

Delete the entire `<script>` block that defines `W`, `PAD`, `INDENT`, `y`, `centerText`, `leftText`, `rightText`, `separator`, `addImage` (the block starting `const W = 576;` and ending after the `addImage` function — currently lines ~227–272). The logo `img` script block immediately above it stays.

- [ ] **Step 3: Replace `buildReceiptXml` to delegate to the module**

Find the `buildReceiptXml(family)` method (currently lines ~466–533) and replace the whole method with:

```javascript
		    	buildReceiptXml(family) {
		    		const height = ReceiptBuilder.buildReceiptCanvas(this.canvasCtx, {
		    			order: this.order,
		    			family,
		    			language: this.activeLanguage,
		    			hasManyFamilies: this.orderHasManyFamilies,
		    			img,
		    		});
		    		return ReceiptBuilder.canvasToEposXml(this.canvasCtx, height);
		    	},
```

- [ ] **Step 4: Delegate the remaining duplicated Vue methods to the module**

Replace these Vue methods so the page has one implementation source. Replace `calculateOrderEntryPrice` (lines ~425–446):

```javascript
		    	calculateOrderEntryPrice(orderEntry) {
		    		return ReceiptBuilder.calculateOrderEntryPrice(orderEntry);
		    	},
```

Replace `groupedOrderEntries` (lines ~392–414):

```javascript
                groupedOrderEntries (orderEntries) {
		    		return ReceiptBuilder.groupedOrderEntries(orderEntries);
		    	},
```

Replace `familyOrderEntries` (lines ~387–391):

```javascript
                familyOrderEntries (orderEntries, family) {
		    		return ReceiptBuilder.familyOrderEntries(orderEntries, family);
		    	},
```

Replace `getTranslation` (lines ~556–560):

```javascript
		    	getTranslation(object, language) {
		    		return ReceiptBuilder.getTranslation(object, language);
		    	},
```

Leave `getHm` removed (it now lives only in the module; it was only used by the old inline `buildReceiptXml`). Confirm no other code references `this.getHm` — if any remains, also delete that reference.

- [ ] **Step 5: Manual verification — receipt parity**

1. Run `ddev start` if not already running.
2. Open an **OPEN** order's print page: `https://sop.ddev.site/orders-app/print-receipt?id=<openOrderId>`.
3. Open the browser devtools console — confirm **no JS errors** and that `receipt-builder.js` loaded (Network tab, 200).
4. Select a family (or all), click the receipt-printer button. Confirm the page POSTs to `/admin/print-jobs/create` (Network tab shows 200) and redirects to `/orders-app/`.
5. Inspect the queued job to confirm XML was produced:
   ```bash
   ddev exec php -r '$p=new PDO("pgsql:host=db;dbname=db","db","db");$r=$p->query("select id,printer,status,length(xml) as xml_len from print_jobs order by id desc limit 1")->fetch();var_export($r);'
   ```
   Expected: a fresh row with `status = pending` and `xml_len` > 0.
6. Visually confirm the rendered/printed receipt layout is unchanged from before the refactor (header `table/family/HH:MM`, logo, dotted item lines, total, "Thank you!"/EN tips footer).

- [ ] **Step 6: Commit**

```bash
git add src/templates/orders_app/print_order_receipt.twig
git commit -m "Refactor orders-app receipt printing to use ReceiptBuilder"
```

---

## Task 4: Add reprint toolbar + controller to the admin order view

Adds the print toolbar and the Vue controller. (PDF export is added in Task 5.)

**Files:**
- Modify: `src/templates/admin/view_order.twig`

- [ ] **Step 1: Add the hidden canvas and toolbar to the header**

In `view_order.twig`, the header currently is:

```twig
	<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
	    <h1>
	    	{{order.getTable.getName}}
	    	/ {{order.getAdults}}
			/ {{order.getMinors}}
			/ &euro;{{order.getPrice}}
	    </h1>
    	<div class="btn-toolbar">
    	</div>
	</div>
```

Replace the empty `<div class="btn-toolbar"></div>` and mount point so it becomes (note the new `id="order-actions"` wrapper enabling Vue on just the toolbar, and the hidden canvas):

```twig
	<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
	    <h1>
	    	{{order.getTable.getName}}
	    	/ {{order.getAdults}}
			/ {{order.getMinors}}
			/ &euro;{{order.getPrice}}
	    </h1>
    	<div class="btn-toolbar" id="order-actions">{% verbatim %}
    		<div class="dropdown me-2" v-if="languages.length > 1">
    			<button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
    				<i class="fa-solid fa-language"></i> {{activeLanguage.name}}
    			</button>
    			<ul class="dropdown-menu">
    				<li v-for="language in languages">
    					<a class="dropdown-item" href="#" @click.prevent="activeLanguage = language">{{language.name}}</a>
    				</li>
    			</ul>
    		</div>
    		<div class="btn-group me-2" v-if="orderHasManyFamilies">
    			<button type="button" class="btn btn-outline-primary" :class="{active: allFamiliesSelected}" @click="toggleAll()">Όλες</button>
    			<button type="button" class="btn btn-outline-primary" v-for="family in orderFamilies" :class="{active: selectedFamilies.includes(family)}" @click="toggleFamily(family)">[{{family}}]</button>
    		</div>
    		<template v-if="receiptPrinters.length == 1">
    			<button type="button" class="btn btn-primary me-2" :disabled="!canAct" @click="print(receiptPrinters[0])">
    				<i class="bi bi-printer"></i> {{receiptPrinters[0].name}}
    			</button>
    		</template>
    		<div class="btn-group me-2" v-else-if="receiptPrinters.length > 1">
    			<button type="button" class="btn btn-primary dropdown-toggle" :disabled="!canAct" data-bs-toggle="dropdown"><i class="bi bi-printer"></i></button>
    			<ul class="dropdown-menu">
    				<li v-for="printer in receiptPrinters"><a class="dropdown-item" href="#" @click.prevent="print(printer)">{{printer.name}}</a></li>
    			</ul>
    		</div>
    		<button type="button" class="btn btn-outline-secondary" :disabled="!canAct" @click="exportPdf()">
    			<i class="bi bi-file-earmark-pdf"></i> PDF
    		</button>
    		<span class="ms-2 align-self-center text-success" v-if="message">{{message}}</span>
    	{% endverbatim %}</div>
	</div>
	<canvas width="576" height="5000" class="d-none" id="receipt-canvas"></canvas>
```

- [ ] **Step 2: Add the `javascript` block with libs and the controller (print only)**

`view_order.twig` currently defines only a `content` block. Append a `javascript` block at the end of the file (after the final `{% endblock %}` of `content`). The order id comes from the query string (same as the page's `?id=`):

```twig
{% block javascript %}
	{{ parent() }}
	<script src="/assets/js/vue.global.prod.js"></script>
	<script src="/assets/js/axios.min.js"></script>
	<script src="/assets/js/lodash.min.js"></script>
	<script src="/assets/js/epos-2.24.0.js"></script>
	<script src="/assets/js/jspdf.umd.min.js"></script>
	<script src="/assets/js/translations.js"></script>
	<script src="/assets/js/receipt-builder.js"></script>
	<script>
		const receiptLogo = new Image();
		receiptLogo.src = '/assets/logo.webp';
	</script>
	<script>
		Vue.createApp({
			data() {
				return {
					order: { table: {}, orderEntryGroups: [] },
					languages: [],
					activeLanguage: {},
					printers: [],
					selectedFamilies: [],
					working: false,
					message: '',
					canvasCtx: null,
				};
			},
			mounted() {
				this.canvasCtx = document.getElementById('receipt-canvas').getContext('2d');
				const id = new URLSearchParams(window.location.search).get('id');

				axios.post('/admin/graph-ql', `{
					order (id: ${id}) {
						id, uuid
						table { id, name },
						adults, minors
						orderEntryGroups {
							createdAt, notes
							orderEntries {
								id, discount, timing, family, quantity, notes, menuItemPrice, weight, isPaid
								menuItem { id, price, translations { name, language }, printers { id, name, printerAddress } },
								orderEntryExtras { name, price },
								orderEntryCancellations { id, createdAt, cancellationReason }
							}
						}
					}
				}`).then(response => {
					this.order = response.data.data.order;
					this.selectedFamilies = [...this.orderFamilies];
				});

				axios.post('/admin/graph-ql?useCachedResults=true', `{
					languages { id, name, isoCode },
					printers { id, name, printerAddress, isReceiptPrinter }
				}`).then(response => {
					this.languages = response.data.data.languages;
					this.activeLanguage = this.languages[0];
					this.printers = response.data.data.printers;
				});
			},
			computed: {
				receiptPrinters() { return _.filter(this.printers, p => p.isReceiptPrinter); },
				orderFamilies() { return ReceiptBuilder.orderFamilies(this.order); },
				orderHasManyFamilies() { return this.orderFamilies.length > 1; },
				allFamiliesSelected() { return _.isEqual([...this.selectedFamilies].sort(), [...this.orderFamilies].sort()); },
				canAct() { return !this.working && this.selectedFamilies.length > 0; },
			},
			methods: {
				toggleFamily(family) {
					const idx = this.selectedFamilies.indexOf(family);
					if (idx === -1) { this.selectedFamilies.push(family); this.selectedFamilies.sort(); }
					else { this.selectedFamilies.splice(idx, 1); }
				},
				toggleAll() {
					this.selectedFamilies = this.allFamiliesSelected ? [] : [...this.orderFamilies];
				},
				buildXml(family) {
					const height = ReceiptBuilder.buildReceiptCanvas(this.canvasCtx, {
						order: this.order,
						family,
						language: this.activeLanguage,
						hasManyFamilies: this.orderHasManyFamilies,
						img: receiptLogo,
					});
					return ReceiptBuilder.canvasToEposXml(this.canvasCtx, height);
				},
				async print(printer) {
					if (!this.canAct) { return; }
					this.working = true;
					this.message = '';
					const xmls = this.selectedFamilies.map(family => this.buildXml(family));
					try {
						await Promise.all(xmls.map(xml =>
							axios.post('/admin/print-jobs/create', { printer: printer.name, xml })
						));
						this.message = 'Στάλθηκε στον εκτυπωτή.';
					} catch (error) {
						alert(error);
					} finally {
						this.working = false;
					}
				},
				exportPdf() { /* implemented in Task 5 */ },
			},
		}).mount('#order-actions');
	</script>
{% endblock %}
```

- [ ] **Step 3: Remove the stray leftover `v-for` markup in the static order list**

The static (server-rendered) order breakdown contains copy-paste cruft that references Vue inside plain Twig. Remove the `v-for` attribute on the inner row (currently around line 31):

```twig
						<div
							class="mb-2"
							v-for="(orderEntry, index) in filterGroupEntries(orderEntryGroup, i)"
						>
```
becomes:
```twig
						<div class="mb-2">
```

Also remove the stray `v-if="orderEntry.quantity > 0"` wrapper around the price in the single-group branch (currently around lines 106–108):
```twig
					      				<span v-if="orderEntry.quantity > 0">
					      				 / &euro;{{orderEntry.getPrice}}
					      				</span>
```
becomes:
```twig
					      				 / &euro;{{orderEntry.getPrice}}
```

- [ ] **Step 4: Manual verification — reprint a past order**

1. Find a non-open (paid/closed) order id:
   ```bash
   ddev exec php -r '$p=new PDO("pgsql:host=db;dbname=db","db","db");$r=$p->query("select id,status from orders where status <> '"'"'OPEN'"'"' order by id desc limit 1")->fetch();var_export($r);'
   ```
2. Open `https://sop.ddev.site/admin/orders/view?id=<thatId>`.
3. Confirm devtools console has **no errors**, the toolbar renders (language dropdown if >1 language, family buttons if multi-family, a Print button/dropdown for receipt printers, and a PDF button).
4. Click Print (pick a receipt printer if multiple). Confirm the POST to `/admin/print-jobs/create` returns 200 and the success message appears.
5. Confirm one job per selected family was queued:
   ```bash
   ddev exec php -r '$p=new PDO("pgsql:host=db;dbname=db","db","db");foreach($p->query("select id,printer,status,length(xml) xml_len from print_jobs order by id desc limit 5") as $r){echo implode(" | ",$r),"\n";}'
   ```
   Expected: fresh `pending` rows (one per selected family) with `xml_len` > 0.

- [ ] **Step 5: Commit**

```bash
git add src/templates/admin/view_order.twig
git commit -m "Add thermal reprint toolbar to admin order view"
```

---

## Task 5: Add PDF export to the admin controller

**Files:**
- Modify: `src/templates/admin/view_order.twig`

- [ ] **Step 1: Implement `exportPdf`**

Replace the placeholder method `exportPdf() { /* implemented in Task 5 */ },` in the controller with:

```javascript
				exportPdf() {
					if (!this.canAct) { return; }
					const { jsPDF } = window.jspdf;
					let pdf = null;

					this.selectedFamilies.forEach((family, index) => {
						const height = ReceiptBuilder.buildReceiptCanvas(this.canvasCtx, {
							order: this.order,
							family,
							language: this.activeLanguage,
							hasManyFamilies: this.orderHasManyFamilies,
							img: receiptLogo,
						});
						const canvas = this.canvasCtx.canvas;
						// Export only the used region (full-width, actual height).
						const slice = document.createElement('canvas');
						slice.width = ReceiptBuilder.W;
						slice.height = height;
						slice.getContext('2d').drawImage(
							canvas, 0, 0, ReceiptBuilder.W, height, 0, 0, ReceiptBuilder.W, height
						);
						const imgData = slice.toDataURL('image/png');

						if (index === 0) {
							pdf = new jsPDF({ unit: 'px', format: [ReceiptBuilder.W, height] });
						} else {
							pdf.addPage([ReceiptBuilder.W, height]);
						}
						pdf.addImage(imgData, 'PNG', 0, 0, ReceiptBuilder.W, height);
					});

					pdf.save(`order-${this.order.id}.pdf`);
				},
```

- [ ] **Step 2: Manual verification — export a past order to PDF**

1. Reload `https://sop.ddev.site/admin/orders/view?id=<pastOrderId>`.
2. Select a family (or all), click **PDF**.
3. Confirm a file `order-<id>.pdf` downloads.
4. Open the PDF: confirm it has **one page per selected family**, and each page's layout is **identical** to the printed receipt (header, logo, item lines, total, footer) with no large blank margins.
5. Switch language to English and re-export: confirm the PDF text (Total/Thank you/tips line) is translated.

- [ ] **Step 3: Commit**

```bash
git add src/templates/admin/view_order.twig
git commit -m "Add client-side PDF export to admin order view"
```

---

## Task 6: Final end-to-end verification

- [ ] **Step 1: Full smoke test**

1. **Refactor safety:** print a live OPEN order from `/orders-app/print-receipt?id=…` — receipt unchanged, job queued.
2. **Past-order print:** from `/admin/orders/view?id=<closedId>`, print to a receipt printer — one `pending` job per selected family, XML non-empty.
3. **Past-order PDF:** from the same page, export PDF — one page per family, layout matches the receipt.
4. **Multi-family + language:** on a multi-family order, deselect one family and export — only selected families appear; switch language and confirm translated strings.
5. **No regressions:** confirm `/admin/orders/view` still shows the static order breakdown below the toolbar, with no leftover `v-for`/`v-if` literals visible in the HTML.

- [ ] **Step 2: Confirm clean working tree**

Run:
```bash
git status
```
Expected: only the intended files committed across Tasks 1–5; nothing unexpected modified.

---

## Self-Review Notes

- **Spec coverage:** shared module (Task 2) ✓; orders-app refactor parity (Task 3) ✓; admin entry point on order-view page (Task 4) ✓; print via existing queue, no backend changes (Task 4) ✓; client-side PDF, one page per family (Task 5) ✓; jsPDF vendored locally (Task 1) ✓; any-status (no OPEN gate added in admin) ✓; language/family controls ✓.
- **No new routes / entities / migrations**, matching the spec's non-goals.
- **Method-name consistency:** `ReceiptBuilder.buildReceiptCanvas` / `canvasToEposXml` / `orderFamilies` / `familyOrderEntries` / `groupedOrderEntries` / `getTranslation` / `calculateOrderEntryPrice` are used identically in Tasks 2–5.
