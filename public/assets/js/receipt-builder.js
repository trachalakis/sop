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

    /**
     * The language a bill opens in, from the GraphQL `languages` list (active rows, in the back office's order): the one
     * marked default, else the first listed. The default is absent from the list when it has been switched off, so then
     * the first active language wins. An empty or missing list gives `{}`, which the pages' print guards refuse.
     */
    function pickLanguage(languages) {
        const list = languages || [];
        return list.find(l => l.isDefault) || list[0] || {};
    }

    /**
     * The translation of `object` in the picked language row (`{ id, name, isoCode }`, from the GraphQL `languages`
     * field). The id is what names a row: two rows can share a two-letter code. A payload fetched without
     * `languageId` is matched on the code instead. No match throws, naming both, because a receipt printed with a
     * missing item name is worse than one that refuses to print.
     */
    function getTranslationFor(object, language) {
        const byId = _.find(object.translations, t => t.languageId != null && String(t.languageId) === String(language.id));
        const found = byId || _.find(object.translations, t => t.languageId == null && t.language == language.isoCode);
        if (!found) {
            throw new Error('No translation of item ' + object.id + ' in ' + (language.name || language.isoCode || language.id));
        }
        return found;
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
            let name = getTranslationFor(orderEntry.menuItem, language).name;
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
        getTranslationFor,
        pickLanguage,
        groupedOrderEntries,
        buildReceiptCanvas,
        canvasToEposXml,
    };
})(window);
