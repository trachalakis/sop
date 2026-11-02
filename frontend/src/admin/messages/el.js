export default {
  common: {
    save: 'Αποθήκευση',
    cancel: 'Ακύρωση',
    close: 'Κλείσιμο',
    delete: 'Διαγραφή',
    keep: 'Διατήρηση',
    ok: 'Εντάξει',
    edit: 'Επεξεργασία',
    add: 'Προσθήκη',
    search: 'Αναζήτηση',
    error: {
      network: 'Δεν ήταν δυνατή η επικοινωνία με τον διακομιστή',
      generic: 'Κάτι πήγε στραβά. Δοκιμάστε ξανά.',
    },
  },
  tables: {
    title: 'Τραπέζια',
    summary: '{n} τραπέζια · {m} κρυφά',
    count: { one: '{n} τραπέζι', other: '{n} τραπέζια' },
    add: 'Προσθήκη τραπεζιού',
    newName: 'Τραπέζι {n}',
    columns: { order: 'Σειρά', table: 'Τραπέζι', shown: 'Ορατό στους σερβιτόρους' },
    shown: 'Ορατό στους σερβιτόρους',
    shownOn: 'Ορατό',
    shownOff: 'Κρυφό',
    hiddenCaption: 'κρυφό',
    hiddenHint: 'Τα κρυφά τραπέζια παραμένουν, αλλά οι σερβιτόροι δεν μπορούν να καθίσουν πελάτες σε αυτά',
    empty: 'Δεν υπάρχουν τραπέζια ακόμη. Προσθέστε το πρώτο.',
    selectPrompt: 'Επιλέξτε ένα τραπέζι για επεξεργασία',
    selectedTitle: 'Τραπέζι',
    name: 'Όνομα',
    moveUp: 'Μετακίνηση πάνω',
    moveDown: 'Μετακίνηση κάτω',
    deselect: 'Κλείσιμο',
    confirmDelete: {
      title: 'Διαγραφή «{name}»;',
      hint: 'Αφαιρείται και από το ιστορικό αναφορών',
    },
    toast: {
      shown: 'Ορατό · {name}',
      hidden: 'Κρυφό · {name}',
      saved: 'Αποθηκεύτηκε · {name}',
      added: 'Προστέθηκε · {name}',
      deleted: 'Διαγράφηκε · {name}',
    },
  },
  menus: {
    title: 'Μενού',
    summary: '{menus} μενού · {items} προϊόντα συνολικά',
    print: 'Εκτύπωση',
    newMenu: 'Νέο μενού',
    inactive: 'ανενεργό',
    settings: 'Ρυθμίσεις μενού',
    noMenu: 'Δεν υπάρχουν μενού ακόμη. Δημιουργήστε το πρώτο.',
    types: { a_la_carte: 'À la carte', take_out: 'Take-out', delivery: 'Delivery', stuff: 'Προσωπικό' },
    itemsCount: { one: '{n} προϊόν', other: '{n} προϊόντα' },
    cats: {
      title: 'Κατηγορίες · {n}',
      all: 'Όλα τα προϊόντα',
      settings: 'Ρυθμίσεις κατηγορίας',
      moveUp: 'Μετακίνηση πάνω',
      moveDown: 'Μετακίνηση κάτω',
      newPlaceholder: 'Νέα κατηγορία',
      add: 'Προσθήκη κατηγορίας',
      added: 'Προστέθηκε · {name}',
    },
    list: {
      searchTitle: 'Αποτελέσματα για «{q}» · {n}',
      catTitle: '{cat} · {n}',
      allTitle: '{menu} · όλα τα {n} προϊόντα',
      copyCat: 'Αντιγραφή κατηγορίας σε…',
      search: 'Αναζήτηση σε όλα τα προϊόντα',
      archived: 'Αρχειοθετημένα',
      addItem: 'Προσθήκη προϊόντος',
      columns: { order: 'Σειρά', item: 'Προϊόν', price: 'Τιμή', options: 'Επιλογές', active: 'Ενεργό', inStock: 'Διαθέσιμο' },
      reorderHint: 'Η αλλαγή σειράς γίνεται μέσα σε μια κατηγορία, χωρίς αναζήτηση',
      moveUp: 'Μετακίνηση πάνω',
      moveDown: 'Μετακίνηση κάτω',
      perKg: '/ κιλό',
      required: 'Υποχρεωτικές ×{n}',
      optional: 'Προαιρετικές ×{n}',
      none: 'Καμία',
      hidden: 'Κρυφό',
      archived: 'Αρχειοθετημένο',
      missingName: 'Χωρίς όνομα {lang}',
      prints: 'Εκτυπώνει: {names}',
      printsInherited: 'Εκτυπώνει: {names} (από την κατηγορία)',
      noDescription: '—',
      selectAll: 'Επιλογή όλων',
      select: 'Επιλογή · {name}',
      editItem: 'Επεξεργασία · {name}',
      activeLabel: 'Ενεργό · {name}',
      stockLabel: 'Διαθέσιμο · {name}',
      emptySearch: 'Δεν βρέθηκαν προϊόντα για «{q}» στο μενού {menu}.',
      emptyCat: 'Δεν υπάρχουν ακόμη προϊόντα σε αυτή την κατηγορία στο μενού {menu}. Προσθέστε ένα, ή αντιγράψτε μια κατηγορία από άλλο μενού.',
      emptyMenu: 'Το μενού {menu} δεν έχει ακόμη προϊόντα. Προσθέστε μια κατηγορία και το πρώτο προϊόν.',
    },
    bulk: {
      selected: { one: '{n} προϊόν επιλεγμένο', other: '{n} προϊόντα επιλεγμένα' },
      copy: 'Αντιγραφή σε άλλο μενού…',
      outOfStock: 'Εκτός διαθεσιμότητας',
      backInStock: 'Ξανά διαθέσιμα',
      clear: 'Καθαρισμός επιλογής',
      stockOff: { one: 'Εκτός διαθεσιμότητας · {n} προϊόν', other: 'Εκτός διαθεσιμότητας · {n} προϊόντα' },
      stockOn: { one: 'Ξανά διαθέσιμο · {n} προϊόν', other: 'Ξανά διαθέσιμα · {n} προϊόντα' },
    },
    item: {
      editKicker: 'Επεξεργασία προϊόντος · {menu} · {cat}',
      newKicker: 'Νέο προϊόν · {menu} · {cat}',
      newTitle: 'Νέο προϊόν',
      name: 'Όνομα ({lang})',
      description: 'Σύντομη περιγραφή ({lang})',
      category: 'Κατηγορία',
      price: 'Τιμή (€)',
      pricePerKg: 'Τιμή ανά κιλό (€)',
      units: { item: 'Τεμάχιο', kg: 'Κιλό', carton: 'Κιβώτιο', liters: 'Λίτρο' },
      perKgHint: 'Η τιμή είναι ανά κιλό· ο σερβιτόρος δίνει το βάρος στην παραγγελία.',
      active: 'Ενεργό',
      activeHint: 'Κλειστό = κρυφό από σερβιτόρους και πελάτες σε αυτό το μενού',
      inStock: 'Διαθέσιμο',
      inStockHint: 'Κλειστό = εμφανίζεται ως μη διαθέσιμο, δεν παραγγέλνεται',
      copy: 'Αντιγραφή σε άλλο μενού…',
      archive: 'Αρχειοθέτηση',
      restore: 'Επαναφορά',
      delete: 'Διαγραφή προϊόντος',
      confirmDelete: { title: 'Διαγραφή «{name}»;', hint: 'Δεν αναιρείται. Αν υπάρχει σε παραγγελίες, αρχειοθετήστε το αντί για διαγραφή.' },
      statistics: 'Στατιστικά',
      recipe: 'Συνταγή',
      hintName: 'Δώστε όνομα.',
      hintPrice: 'Δώστε τιμή.',
      hintGroup: 'Κάθε ομάδα επιλογών χρειάζεται όνομα και τουλάχιστον μία επιλογή.',
      hintRequired: 'Έχει υποχρεωτικές επιλογές: ο σερβιτόρος πρέπει να διαλέξει.',
      hintOneTap: 'Χωρίς υποχρεωτικές επιλογές: προστίθεται με ένα πάτημα.',
      save: 'Αποθήκευση',
      create: 'Προσθήκη προϊόντος',
      toast: {
        saved: 'Αποθηκεύτηκε · {name}',
        added: 'Προστέθηκε · {name}',
        deleted: 'Διαγράφηκε · {name}',
        archived: 'Αρχειοθετήθηκε · {name}',
        restored: 'Επαναφέρθηκε · {name}',
        active: 'Ενεργό · {name}',
        hidden: 'Κρυφό · {name}',
        inStock: 'Διαθέσιμο · {name}',
        outOfStock: 'Μη διαθέσιμο · {name}',
      },
    },
    translations: {
      noDefault: 'Η προεπιλεγμένη γλώσσα δεν είναι στις ενεργές γλώσσες. Ορίστε μια ενεργή προεπιλογή πριν ονομάσετε κάτι.',
      others: 'Άλλες γλώσσες',
      ok: '✓',
      missing: 'λείπει',
      hint: 'Αν αφήσετε μια γλώσσα κενή, οι πελάτες βλέπουν το {lang} κείμενο.',
    },
    printers: {
      // An item's own list REPLACES its category's default; an empty one inherits it (spec 2026-11-01 1.2, 1.4). These
      // strings were removed by ruling 17 while nothing honoured inheritance at print time, and are back because the
      // composer now reads effectivePrinters. They name the category because the drawer can change the category and
      // the printers in one save.
      itemHint: 'Οι εκτυπωτές που επιλέγετε εδώ αντικαθιστούν την προεπιλογή της κατηγορίας.',
      itemInherited: 'Κληρονομεί από την κατηγορία «{cat}»: {names}',
      itemNowhere: 'Το προϊόν δεν εκτυπώνεται πουθενά: δεν έχει δικούς του εκτυπωτές και η κατηγορία «{cat}» δεν έχει προεπιλογή.',
      itemOptIn: 'Αν αδειάσετε τη λίστα, το προϊόν θα εκτυπώνεται όπως η κατηγορία «{cat}»: {names}.',
      itemOptInNone: 'Αν αδειάσετε τη λίστα, το προϊόν δεν θα εκτυπώνεται πουθενά: η κατηγορία «{cat}» δεν έχει προεπιλογή.',
      itemMoves: 'Με την αλλαγή κατηγορίας το προϊόν θα εκτυπώνεται στην προεπιλογή της «{cat}»: {names}.',
      itemMovesNowhere: 'Με την αλλαγή κατηγορίας το προϊόν δεν θα εκτυπώνεται πουθενά: η «{cat}» δεν έχει προεπιλογή εκτυπωτών.',
      // The category drawer shows TWO different facts and the labels are what keep them apart: the category's own
      // default (editable, what an item with no printers of its own inherits) and what its items actually print to
      // today (derived from the items, read-only).
      catDefaultTitle: 'Προεπιλογή κατηγορίας',
      catDefaultHint: 'Τα προϊόντα χωρίς δικούς τους εκτυπωτές εκτυπώνονται εδώ.',
      catDefaultEmptyWarning: {
        one: '{n} προϊόν κληρονομεί αυτή την προεπιλογή και δεν θα εκτυπώνεται πουθενά αν την αδειάσετε.',
        other: '{n} προϊόντα κληρονομούν αυτή την προεπιλογή και δεν θα εκτυπώνονται πουθενά αν την αδειάσετε.',
      },
      catTitle: 'Εκτυπωτές ορισμένοι στα ίδια τα προϊόντα',
      catDerivedHint: 'Μόνο ανάγνωση. Τα προϊόντα που δεν έχουν δικούς τους εκτυπωτές εκτυπώνονται στην προεπιλογή παραπάνω και δεν εμφανίζονται εδώ.',
      catEmpty: 'Κανένα προϊόν δεν έχει δικούς του εκτυπωτές· όσα δεν έχουν ακολουθούν την προεπιλογή παραπάνω.',
      catPartial: '{name} · μόνο σε μερικά προϊόντα',
    },
    groups: {
      title: 'Ομάδες επιλογών',
      defaultsTitle: 'Προεπιλεγμένες επιλογές',
      empty: 'Προσθέστε ομάδα για πράγματα όπως μέγεθος, ψήσιμο, συνοδευτικά ή έξτρα.',
      add: 'Νέα ομάδα επιλογών',
      addChoice: 'Επιλογή',
      titlePlaceholder: 'Όνομα ομάδας (π.χ. Μέγεθος)',
      required: 'Υποχρεωτικές',
      optional: 'Προαιρετικές',
      mustPick: 'πρέπει να επιλέξει',
      upTo: 'έως',
      choicePlaceholder: 'Όνομα επιλογής',
      pricePrefix: '+€',
      remove: 'Αφαίρεση ομάδας',
      removeChoice: 'Αφαίρεση επιλογής',
      fewer: 'Λιγότερες',
      more: 'Περισσότερες',
    },
    cat: {
      kicker: 'Κατηγορία · {menu}',
      items: { one: '{n} προϊόν στην κατηγορία', other: '{n} προϊόντα στην κατηγορία' },
      applyNone: 'Δεν υπάρχουν προϊόντα',
      applyNoGroups: '{n} προϊόντα · προσθέστε ομάδα για να εφαρμοστεί',
      applyNeeded: '{k} από {n} προϊόντα δεν έχουν κάποιες από αυτές τις ομάδες',
      applyDone: 'Όλα τα {n} προϊόντα τις έχουν ήδη',
      apply: 'Προσθήκη στα υπάρχοντα',
      applied: 'Προστέθηκαν σε {n} προϊόντα',
      delete: 'Διαγραφή κατηγορίας',
      deleteBlocked: 'Μετακινήστε ή διαγράψτε πρώτα τα {n} προϊόντα',
      confirmDelete: { title: 'Διαγραφή κατηγορίας «{name}»;', hint: 'Η κατηγορία είναι κενή και θα αφαιρεθεί από το μενού.' },
      statistics: 'Στατιστικά',
      save: 'Αποθήκευση κατηγορίας',
      toast: { saved: 'Αποθηκεύτηκε · {name}', deleted: 'Διαγράφηκε · {name}' },
    },
    copy: {
      title: 'Αντιγραφή {what}',
      catWhat: '{cat} ({n} προϊόντα)',
      itemsWhat: '{n} προϊόντα',
      sub: 'Τα προϊόντα αντιγράφονται με τις μεταφράσεις, τις τιμές και τις επιλογές τους. Τα αρχειοθετημένα παραλείπονται.',
      targets: 'Σε ποια μενού',
      overwrite: 'Αντικατάσταση προϊόντων με το ίδιο όνομα',
      overwriteHint: 'Κλειστό = τα ομώνυμα προϊόντα στο μενού προορισμού παραλείπονται',
      note: 'Τα αντίγραφα είναι ανεξάρτητα: αλλαγές σε ένα μενού δεν επηρεάζουν τα άλλα.',
      submit: 'Αντιγραφή σε {names}',
      pick: 'Επιλέξτε μενού',
      result: 'Αντιγράφηκαν {copied}, παραλείφθηκαν {skipped}',
    },
    menu: {
      newTitle: 'Νέο μενού',
      editTitle: 'Ρυθμίσεις μενού',
      name: 'Όνομα',
      note: 'Σημείωση (πού και πότε)',
      notePlaceholder: 'π.χ. Βεράντα · Σαβ–Κυρ',
      type: 'Τύπος',
      typeDesc: { a_la_carte: 'Το κύριο μενού της σάλας', take_out: 'Για παραγγελίες take-away', delivery: 'Για διανομή', stuff: 'Για το προσωπικό' },
      startWith: 'Ξεκίνημα με',
      empty: 'Κενό μενού',
      emptyDesc: 'Χωρίς κατηγορίες και προϊόντα',
      copyOf: 'Αντίγραφο του {menu}',
      copyOfDesc: '{sections} κατηγορίες, {items} προϊόντα',
      active: 'Ενεργό',
      activeHint: 'Κλειστό = δεν εμφανίζεται σε σερβιτόρους και πελάτες',
      create: 'Δημιουργία μενού',
      save: 'Αποθήκευση',
      toast: { created: 'Δημιουργήθηκε · {name}', saved: 'Αποθηκεύτηκε · {name}' },
    },
  },
  supplies: {
    title: 'Προμήθειες',
    summary: {
      line: '{supplies} σε {groups} · {suppliers}',
      supplies: { one: '{n} προμήθεια', other: '{n} προμήθειες' },
      groups: { one: '{n} κατηγορία', other: '{n} κατηγορίες' },
      suppliers: { one: '{n} προμηθευτής', other: '{n} προμηθευτές' },
    },
    summaryNoSupplier: ' · {k} χωρίς προμηθευτή',
    shoppingLink: 'Οι λίστες αγορών ζουν στο Shopping →',
    addSupply: 'Προσθήκη προμήθειας',
    addSupplier: 'Προσθήκη προμηθευτή',
    tabs: { supplies: 'Προμήθειες', suppliers: 'Προμηθευτές' },
    days: { short: ['Δευ', 'Τρί', 'Τετ', 'Πέμ', 'Παρ', 'Σάβ', 'Κυρ'], everyDay: 'κάθε μέρα', monSat: 'Δευ–Σάβ', monFri: 'Δευ–Παρ', none: 'Χωρίς παράδοση · παραλαβή' },
    cats: {
      title: 'Κατηγορίες', all: 'Όλες οι προμήθειες', newPlaceholder: 'Νέα κατηγορία', add: 'Προσθήκη κατηγορίας', rename: 'Μετονομασία', delete: 'Διαγραφή',
      deleteBlocked: 'Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες', confirmDelete: 'Διαγραφή της κενής κατηγορίας «{name}»;',
      moveUp: 'Μετακίνηση πάνω', moveDown: 'Μετακίνηση κάτω', added: 'Προστέθηκε · {name}', renamed: 'Μετονομάστηκε · {name}', deleted: 'Διαγράφηκε · {name}',
    },
    list: {
      catTitle: '{cat} · {n}', allTitle: 'Όλες οι προμήθειες · {n}', searchTitle: 'Αποτελέσματα για «{q}» · {n}',
      search: 'Αναζήτηση προμήθειας, κατηγορίας ή προμηθευτή', searchSuppliers: 'Αναζήτηση προμηθευτή',
      columns: { supply: 'Προμήθεια', category: 'Κατηγορία', unit: 'Μονάδα', preferred: 'Προτιμώμενος προμηθευτής', also: 'Επίσης από', supplier: 'Προμηθευτής', contact: 'Επικοινωνία', supplies: 'Προμήθειες', delivers: 'Παραδίδει', preferredFor: 'Προτιμώμενος για' },
      noSupplier: 'Χωρίς προμηθευτή', inactive: 'Ανενεργή', none: '—', perUnit: '€{price} / {unit}', missingBase: 'Λείπει το περιεχόμενο',
      preferredFor: { one: '{n} προμήθεια', other: '{n} προμήθειες' },
      emptySearch: 'Δεν βρέθηκε τίποτα για «{q}».', emptyCat: 'Τίποτα στην κατηγορία {cat} ακόμη. Προσθέστε μια προμήθεια.', emptyAll: 'Δεν υπάρχουν προμήθειες ακόμη.', emptySuppliers: 'Δεν υπάρχουν προμηθευτές ακόμη.',
      edit: 'Επεξεργασία · {name}',
    },
    supply: {
      newTitle: 'Νέα προμήθεια', newKicker: 'Στην κατηγορία {cat}', kicker: '{cat} · {supplier}',
      name: 'Όνομα', category: 'Κατηγορία', unit: 'Μονάδα',
      preferred: 'Προτιμώμενος προμηθευτής', preferredHint: 'από ποιον παραγγέλνετε συνήθως', noSupplier: 'Χωρίς προμηθευτή', also: 'Επίσης', alsoOn: 'Επίσης ✓',
      alsoHint: '«Επίσης» σημαίνει εφεδρικός προμηθευτής για όταν ο προτιμώμενος δεν μπορεί να παραδώσει.', filterSuppliers: 'Φίλτρο προμηθευτών', delivers: 'παραδίδει {days}',
      price: 'Τελευταία τιμή (€ ανά {unit})', priceHint: 'προαιρετική', previousPrice: 'Προηγούμενη €{price} · έως {date}',
      baseQuantity: 'Περιεχόμενο μονάδας', baseUnit: 'Μονάδα περιεχομένου', baseUnits: { g: 'Γραμμάρια', ml: 'Μιλιλίτρα', pc: 'Τεμάχια' },
      baseHint: 'Πόσα {base} έχει ένα {unit} — χρειάζεται για το κόστος στις συνταγές.',
      vat: 'ΦΠΑ %', vatNone: '—', active: 'Ενεργή', activeHint: 'Οι ανενεργές δεν εμφανίζονται στις λίστες αγορών', note: 'Σημείωση', noteHint: 'προαιρετική',
      delete: 'Διαγραφή προμήθειας', confirmDelete: 'Διαγραφή «{name}»;', hintName: 'Δώστε όνομα.', close: 'Κλείσιμο', discard: 'Απόρριψη', save: 'Αποθήκευση', create: 'Προσθήκη προμήθειας',
      toast: { saved: 'Αποθηκεύτηκε · {name}', added: 'Προστέθηκε · {name}', deleted: 'Διαγράφηκε · {name}' },
    },
    supplier: {
      newTitle: 'Νέος προμηθευτής', kicker: 'Προτιμώμενος για {preferred} · εφεδρικός για {backup}', suppliesCount: { one: '{n} προμήθεια', other: '{n} προμήθειες' },
      company: 'Εταιρεία', contact: 'Υπεύθυνος επικοινωνίας', telephone: 'Τηλέφωνο', email: 'Email', emailHint: 'για αποστολή παραγγελιών', days: 'Ημέρες παράδοσης', daysNone: 'Καμία = παραλαβή από εμάς',
      note: 'Σημείωση', noteHint: 'ώρα παραγγελίας, ελάχιστη παραγγελία, όροι πληρωμής…',
      infoNew: 'Μόλις αποθηκευτεί, επιλέξτε τον σε κάθε προμήθεια που παραδίδει.', infoPreferred: { one: 'Προτιμώμενος προμηθευτής για {n} προμήθεια. Αν διαγραφεί, μένει χωρίς προμηθευτή.', other: 'Προτιμώμενος προμηθευτής για {n} προμήθειες. Αν διαγραφεί, μένουν χωρίς προμηθευτή.' }, infoNone: 'Δεν είναι ακόμη προτιμώμενος για καμία προμήθεια.', infoInvoices: { one: 'Έχει {n} τιμολόγιο — δεν διαγράφεται', other: 'Έχει {n} τιμολόγια — δεν διαγράφεται' },
      delete: 'Διαγραφή προμηθευτή', confirmDelete: 'Διαγραφή «{name}»;', confirmDeleteHint: { one: '{n} προμήθεια θα μείνει χωρίς προτιμώμενο προμηθευτή.', other: '{n} προμήθειες θα μείνουν χωρίς προτιμώμενο προμηθευτή.' },
      hintName: 'Δώστε όνομα.', close: 'Κλείσιμο', discard: 'Απόρριψη', save: 'Αποθήκευση', create: 'Προσθήκη προμηθευτή',
      toast: { saved: 'Αποθηκεύτηκε · {name}', added: 'Προστέθηκε · {name}', deleted: 'Διαγράφηκε · {name}' },
    },
  },
  recipes: {
    title: 'Συνταγές',
    kind: { dish: 'Πιάτο', prep: 'Παρασκευή' },
    units: { g: 'Γραμμάρια', ml: 'Μιλιλίτρα', pc: 'Τεμάχια', portion: 'Μερίδα' },
    unitsShort: { g: 'g', ml: 'ml', pc: 'τεμ.', portion: 'μερίδα' },
    purchaseUnits: { kg: 'kg', liters: 'lt', item: 'τεμ.', carton: 'κιβώτιο', crate: 'τελάρο', bottle: 'μπουκάλι', pack: 'πακέτο' },
    summary: {
      line: '{dishes} · {preps}',
      dishes: { one: '{n} συνταγή πιάτου', other: '{n} συνταγές πιάτων' },
      preps: { one: '{n} παρασκευή', other: '{n} παρασκευές' },
      unlinked: { one: ' · {n} προϊόν μενού χωρίς συνταγή', other: ' · {n} προϊόντα μενού χωρίς συνταγή' },
    },
    newDish: '+ Νέα συνταγή πιάτου',
    newPrep: '+ Νέα παρασκευή',
    newName: { dish: 'Νέα συνταγή', prep: 'Νέα παρασκευή' },
    createFor: 'Δημιουργία συνταγής για {item}',
    unnamed: 'Χωρίς όνομα',
    list: {
      aria: 'Συνταγές',
      search: 'Αναζήτηση συνταγής',
      filterLabel: 'Φίλτρο συνταγών',
      filters: { all: 'Όλες', dish: 'Πιάτα', prep: 'Παρασκευές' },
      empty: 'Καμία συνταγή δεν ταιριάζει.',
      unlinked: {
        one: '{n} προϊόν μενού δεν έχει συνταγή — το κόστος του είναι άγνωστο στις αναφορές.',
        other: '{n} προϊόντα μενού δεν έχουν συνταγή — το κόστος τους είναι άγνωστο στις αναφορές.',
      },
      allLinked: 'Κάθε προϊόν μενού έχει συνταγή.',
      cost: { portion: '{price} / μερίδα', per100: '{price} / 100 {unit}', piece: '{price} / τεμ.', other: '{price} / {unit}' },
      yield: { dish: { one: '{n} μερίδα', other: '{n} μερίδες' }, batch: '{n} {unit} ανά παρτίδα' },
      sub: {
        dish: { one: '{n} προϊόν μενού', other: '{n} προϊόντα μενού' },
        dishNone: 'Δεν είναι σε μενού',
        prep: { one: 'Σε {n} συνταγή', other: 'Σε {n} συνταγές' },
        prepNone: 'Δεν χρησιμοποιείται',
      },
    },
    fc: {
      chip: '{n}% food cost',
      none: '—',
      note: 'Food cost = κόστος συνταγής ÷ τιμή μενού. Στόχος 25–35% στο φαγητό.',
    },
    editor: {
      empty: 'Διαλέξτε μια συνταγή αριστερά, ή ξεκινήστε μια νέα.',
      name: 'Όνομα συνταγής',
      namePlaceholder: 'Όνομα συνταγής',
      hintName: 'Δώστε όνομα.',
      kind: 'Τύπος',
      makes: 'κάνει',
      yield: 'Απόδοση',
      yieldUnit: 'Μονάδα απόδοσης',
      yieldInvalid: 'Δώστε αριθμό μεγαλύτερο από μηδέν.',
      portions: { one: 'μερίδα', other: 'μερίδες' },
      perBatch: 'ανά παρτίδα',
      cost: {
        perPortion: 'Κόστος ανά μερίδα',
        per100: 'Κόστος ανά 100 {unit}',
        perPiece: 'Κόστος ανά τεμάχιο',
        subIngredients: { one: '{n} υλικό · με τις τελευταίες τιμές', other: '{n} υλικά · με τις τελευταίες τιμές' },
        subBatch: 'παρτίδα {price} · με τις τελευταίες τιμές',
      },
      ingredients: {
        columns: { ingredient: 'Υλικό', quantity: 'Ποσότητα', cost: 'Κόστος' },
        prepChip: 'ΠΑΡΑΣΚΕΥΗ',
        empty: 'Κανένα υλικό ακόμη — προσθέστε προμήθειες ή παρασκευές.',
        add: '+ Προσθήκη υλικού',
        remove: 'Αφαίρεση {name}',
        quantityOf: 'Ποσότητα: {name}',
        quantityInvalid: 'Δώστε έναν αριθμό, π.χ. 12,5.',
        removedName: 'Υλικό που διαγράφηκε',
        confirmLast: 'Αφαίρεση του μοναδικού υλικού;',
        confirmLastHint: 'Η συνταγή θα μείνει χωρίς υλικά και το κόστος της θα γίνει μηδέν.',
        confirmLastYes: 'Αφαίρεση',
      },
      line: {
        supply: '{price} / {unit} · {share}% του κόστους',
        prep: '{price} ανά 100 {unit} · {share}% του κόστους',
        prepPiece: '{price} ανά τεμ. · {share}% του κόστους',
        share: '{share}% του κόστους',
        problem: {
          missing_base_quantity: 'Λείπει το περιεχόμενο της μονάδας — ορίστε το στις Προμήθειες',
          missing_record: 'Διαγράφηκε — αφαιρέστε τη γραμμή',
          cycle: 'Κυκλική αναφορά — αφαιρέστε τη γραμμή',
          zero_yield: 'Η απόδοση της παρασκευής είναι μηδέν — ορίστε την στη συνταγή της',
          nested_problem: 'Πρόβλημα μέσα στην παρασκευή — ανοίξτε τη να το δείτε',
          unknown: 'Πρόβλημα στη γραμμή — ελέγξτε το υλικό',
        },
      },
      method: 'Μέθοδος',
      methodHint: 'σύντομες οδηγίες για την κουζίνα· εμφανίζονται στην οθόνη κουζίνας όταν πατήσουν το πιάτο',
      methodPlaceholder: 'Βήματα, θερμοκρασίες, σερβίρισμα…',
      delete: 'Διαγραφή συνταγής',
      duplicate: 'Αντίγραφο',
      print: 'Εκτύπωση',
      confirmDelete: 'Διαγραφή «{name}»;',
      confirmDeleteLoses: {
        one: '{n} προϊόν μενού θα μείνει χωρίς συνταγή.',
        other: '{n} προϊόντα μενού θα μείνουν χωρίς συνταγή.',
      },
      confirmDeleteYes: 'Διαγραφή',
      keep: 'Διατήρηση',
      saveNote: 'Αποθηκεύεται αυτόματα · τα κόστη χρησιμοποιούν τις τελευταίες τιμές από τις Προμήθειες',
    },
    picker: {
      title: 'Προσθήκη υλικού',
      search: 'Αναζήτηση προμηθειών και παρασκευών',
      close: 'Κλείσιμο',
      preparations: 'Παρασκευές',
      supplies: 'Προμήθειες',
      prepSub: '{price} ανά 100 {unit}',
      prepSubPiece: '{price} ανά τεμ.',
      supplySub: '{price} / {unit}',
      noPrice: 'Χωρίς τιμή',
      missingBase: 'Λείπει το περιεχόμενο — ορίστε το στις Προμήθειες',
      empty: 'Δεν βρέθηκε τίποτα. Τα νέα υλικά δημιουργούνται στις Προμήθειες.',
      note: 'Τα νέα υλικά δημιουργούνται στις Προμήθειες',
    },
    panels: {
      menu: {
        title: 'Στο μενού',
        sold: '{menu} · πωλείται {price}',
        none: 'Δεν είναι συνδεδεμένη με κανένα προϊόν μενού ακόμη.',
        link: '+ Σύνδεση προϊόντος μενού…',
        linkLabel: 'Σύνδεση προϊόντος μενού',
        linkOption: '{name} · {menu} · {price}',
        unlink: 'Αποσύνδεση {name}',
      },
      usedIn: {
        title: 'Χρησιμοποιείται σε',
        none: 'Δεν χρησιμοποιείται σε καμία συνταγή ακόμη.',
        perPortion: '{quantity} {unit} ανά μερίδα',
        perBatch: '{quantity} {unit} ανά παρτίδα',
        open: 'Άνοιγμα {name}',
      },
    },
    toast: {
      created: 'Δημιουργήθηκε · {name}',
      duplicated: 'Δημιουργήθηκε αντίγραφο · {name}',
      deleted: 'Διαγράφηκε · {name}',
      added: 'Προστέθηκε · {name}',
      removed: 'Αφαιρέθηκε · {name}',
      linked: 'Συνδέθηκε · {name}',
      unlinked: 'Αποσυνδέθηκε · {name}',
    },
  },
  staff: {
    title: 'Προσωπικό', summary: '{a} ενεργοί · {s} στη βάρδια · {i} ανενεργοί',
    add: '+ Νέο άτομο',
    tabs: { people: 'Άτομα', roles: 'Ρόλοι & άδειες' },
    filters: { all: 'Όλοι ενεργοί', onShift: 'Στη βάρδια', inactive: 'Ανενεργοί', allRoles: 'Όλοι οι ρόλοι', role: 'Ρόλος', aria: 'Φίλτρα προσωπικού' },
    search: 'Αναζήτηση ονόματος ή email',
    editPerson: 'Επεξεργασία: {name}',
    columns: { name: 'Όνομα', roles: 'Ρόλοι', pin: 'PIN', rate: '€/ώρα', last: 'Τελευταία βάρδια', status: 'Κατάσταση' },
    status: { onShift: 'Στη βάρδια', active: 'Ενεργός', inactive: 'Ανενεργός' },
    last: { never: 'Ποτέ', today: 'Σήμερα {time}', onShift: 'Στη βάρδια' },
    empty: 'Κανένας δεν ταιριάζει με αυτό το φίλτρο',
    noRoles: 'Χωρίς ρόλο δεν μπορεί να συνδεθεί πουθενά',
    pinMask: '••••',
    missing: 'Λείπουν: {list}',
    drawer: {
      newTitle: 'Νέο άτομο', neverSignedIn: 'δεν έχει χτυπήσει κάρτα', lastSeen: 'τελευταία βάρδια {when}',
      name: 'Όνομα', namePlaceholder: 'Όνομα και αρχικό επωνύμου',
      roles: 'Ρόλοι', rolesHint: '— ο ρόλος ορίζει τι μπορεί να ανοίξει και σε ποια βάρδια μπαίνει',
      pin: 'PIN', pinHint: '— με αυτό συνδέεται στην εφαρμογή· δεν φαίνεται ξανά',
      newPin: 'Νέο PIN', pinTold: 'Πείτε το στον/στην {name} — δεν εμφανίζεται ξανά',
      email: 'Email', emailHint: 'Αυτό είναι το όνομα χρήστη για τη σύνδεση',
      phone: 'Τηλέφωνο', optional: '(προαιρετικό)', rate: '€ ανά ώρα', notes: 'Σημειώσεις',
      activeOn: 'Ενεργός — μπορεί να συνδεθεί', activeOff: 'Ανενεργός — δεν μπορεί να συνδεθεί',
      activeHint: 'Οι ανενεργοί δεν συνδέονται αλλά κρατούν το ιστορικό τους στις αναφορές',
      deleteAsk: 'Διαγραφή {name}; Οι πωλήσεις του/της μένουν στις αναφορές.',
      rateHint: 'Δεν μπορεί να αδειάσει — γράψτε 0 αν δεν πληρώνεται',
      selfHint: 'Δεν μπορείτε να απενεργοποιήσετε ή να διαγράψετε τον εαυτό σας',
    },
    roles: {
      matrixTitle: 'Τι μπορούν να κάνουν', otherGroup: 'Άλλα', always: 'Πάντα', people: { one: '{n} άτομο', other: '{n} άτομα' },
      howTitle: 'Πώς δουλεύουν οι ρόλοι',
      how1: 'Κάθε άτομο μπορεί να έχει πολλούς ρόλους: ο ρόλος ορίζει τι ανοίγει στην εφαρμογή και σε ποια βάρδια μπαίνει στο πρόγραμμα.',
      how2: 'Ο webmaster βλέπει τα πάντα και δεν περιορίζεται.',
      how3: 'Ό,τι δεν εμφανίζεται εδώ είναι κλειστό για όλους εκτός από τον webmaster.',
      how4: 'Η σύνδεση γίνεται με email και PIN. Οι αλλαγές ισχύουν στην επόμενη σύνδεση.',
      listTitle: 'Ρόλοι', addRole: '+ Νέος ρόλος', roleName: 'Κωδικό όνομα', roleLabel: 'Όνομα', minHours: 'Ελάχιστες ώρες',
      reserved: 'Το όνομα χρησιμοποιείται από τον κώδικα και δεν αλλάζει',
      deleteAsk: 'Διαγραφή του ρόλου {name};',
      editRole: 'Επεξεργασία ρόλου: {name}', noGrants: 'Καμία άδεια', ghost: { one: 'Ρόλος που δεν υπάρχει πια: {names}', other: 'Ρόλοι που δεν υπάρχουν πια: {names}' }, hoursHint: 'Κενό αν δεν υπάρχει στόχος',
    },
    toast: { saved: 'Αποθηκεύτηκε · {name}', deleted: 'Διαγράφηκε · {name}', roleSaved: 'Ο ρόλος αποθηκεύτηκε · {name}', roleDeleted: 'Ο ρόλος διαγράφηκε · {name}', permission: 'Η άδεια ενημερώθηκε' },
  },
  languages: {
    title: 'Γλώσσες',
    // {name} is the default language's English name, as the design reads it.
    summary: {
      line: '{languages} · {name} είναι η προεπιλογή · {active}',
      lineNoDefault: '{languages} · {active}',
      languages: { one: '{n} γλώσσα', other: '{n} γλώσσες' },
      active: { one: '{n} ενεργή', other: '{n} ενεργές' },
    },
    // One key for the header button, the add dialog's title and its submit button.
    add: 'Προσθήκη γλώσσας',
    tabs: { languages: 'Γλώσσες', strings: 'Κείμενα' },
    // The API's own refusals (409 in `message`, 422 in `fields`) are shown as the API sends them; only what the screen says first lives here.
    list: {
      columns: { order: 'Σειρά', language: 'Γλώσσα', default: 'Προεπιλογή', active: 'Κατάσταση', progress: 'Μεταφράσεις' },
      makeDefault: 'Ορισμός της {name} ως προεπιλογής',
      defaultNote: 'Η αλλαγή της προεπιλογής δεν μεταφράζει τίποτα: αν η διεπαφή της γλώσσας δεν είναι ολοκληρωμένη, το back office συνεχίζει να εμφανίζεται στα Ελληνικά.',
      activeOn: 'Ενεργή',
      activeOff: 'Ανενεργή',
      activeLabel: 'Ενεργή · {name}',
      defaultStaysActive: 'Η προεπιλεγμένη γλώσσα μένει ενεργή',
      source: 'Γλώσσα κειμένων',
      sourceHint: 'Τα κείμενα της εφαρμογής είναι γραμμένα σε αυτή τη γλώσσα και δεν μεταφράζονται',
      missingNames: {
        one: 'Λείπει το όνομα σε {n} προϊόν ή κατηγορία — συμπληρώστε το πριν την ορίσετε προεπιλογή',
        other: 'Λείπει το όνομα σε {n} προϊόντα ή κατηγορίες — συμπληρώστε τα πριν την ορίσετε προεπιλογή',
      },
      moveUp: 'Μετακίνηση πάνω',
      moveDown: 'Μετακίνηση κάτω',
      remove: 'Αφαίρεση {name}',
      notDeletable: 'Έχει μεταφράσεις ή είναι η προεπιλογή — απενεργοποιήστε την αντί να την αφαιρέσετε',
      confirmRemove: { title: 'Αφαίρεση της γλώσσας «{name}»;', hint: 'Δεν έχει καμία μετάφραση· μπορείτε να την προσθέσετε ξανά οποτεδήποτε.', yes: 'Αφαίρεση' },
      orderNote: 'Η σειρά είναι η σειρά με την οποία εμφανίζονται οι γλώσσες στους λογαριασμούς.',
      empty: 'Δεν υπάρχουν γλώσσες ακόμη. Προσθέστε την πρώτη.',
    },
    progress: {
      complete: { one: 'Ολοκληρωμένη · {n} κείμενο', other: 'Ολοκληρωμένη · {n} κείμενα' },
      missing: { one: '{n} από {total} κείμενα λείπει', other: '{n} από {total} κείμενα λείπουν' },
      withParts: '{missing} · {parts}',
      parts: { interface: 'διεπαφή {done}/{total}', items: 'προϊόντα {done}/{total}', sections: 'κατηγορίες {done}/{total}' },
      percent: '{n}%',
      label: 'Πρόοδος μετάφρασης · {name}',
    },
    scope: {
      title: 'Τι μεταφράζεται',
      notYet: 'δεν μεταφράζεται ακόμη',
      rows: {
        interface: { name: 'Διεπαφή εφαρμογής', who: 'Κουμπιά, οθόνες, μηνύματα · τα μεταφράζετε στα Κείμενα' },
        items: { name: 'Ονόματα προϊόντων μενού', who: 'Τα μεταφράζετε στα Μενού · εμφανίζονται στους πελάτες στους λογαριασμούς και στο QR μενού' },
        sections: { name: 'Κατηγορίες', who: 'Τα μεταφράζετε στα Μενού' },
        receipt: { name: 'Κείμενα λογαριασμών, αποδείξεων και μηνυμάτων κρατήσεων', who: 'Σταθερά κείμενα · δεν είναι ακόμη μεταφράσιμα' },
      },
    },
    addDialog: {
      search: 'Αναζήτηση γλώσσας',
      empty: 'Δεν βρέθηκε γλώσσα. Γράψτε τον κωδικό και το όνομά της παρακάτω.',
      allAdded: 'Όλες οι γλώσσες του καταλόγου έχουν ήδη προστεθεί.',
      customTitle: 'Άλλη γλώσσα',
      // Labels the field the API calls `locale`: a refusal arrives as `fields.locale`, not `fields.code`.
      code: 'Κωδικός',
      codeHint: 'π.χ. pt ή pt_BR',
      name: 'Όνομα',
      nameHint: 'στη γλώσσα της, έως 32 χαρακτήρες',
    },
    strings: {
      search: 'Αναζήτηση κειμένου ή μετάφρασης',
      filters: { all: 'Όλα', untranslated: 'Χωρίς μετάφραση' },
      columns: { label: 'Κείμενο' },
      inputLabel: '{language} · {label}',
      inactive: 'Δεν χρησιμοποιείται πια σε καμία οθόνη',
      count: { one: '{n} κείμενο', other: '{n} κείμενα' },
      page: 'Σελίδα {page} από {pages}',
      previous: 'Προηγούμενη',
      next: 'Επόμενη',
      empty: 'Δεν υπάρχουν κείμενα ακόμη.',
      // A page past the end: the store may be full and the filter may match plenty, one page back. Reachable from a
      // hand-edited ?page=, which the page action serves as asked for rather than clamping.
      emptyPage: 'Αυτή η σελίδα δεν υπάρχει πια. Γυρίστε στην προηγούμενη.',
      emptySearch: 'Δεν βρέθηκε τίποτα για «{q}».',
      emptyUntranslated: 'Όλα τα κείμενα έχουν μετάφραση.',
      noLanguages: 'Δεν υπάρχει ενεργή γλώσσα για μετάφραση. Προσθέστε ή ενεργοποιήστε μία στις Γλώσσες.',
      sourceNote: 'Τα κείμενα είναι γραμμένα στα Ελληνικά και μεταφράζονται στις παρακάτω γλώσσες. Αποθηκεύονται μόλις φύγετε από το πεδίο.',
    },
    // No toast for a saved translation: the Κείμενα inputs save on blur and stay silent on success, like the Recipes quantities.
    toast: {
      added: 'Προστέθηκε · {name}',
      saved: 'Αποθηκεύτηκε · {name}',
      removed: 'Αφαιρέθηκε · {name}',
      defaultSet: 'Προεπιλογή · {name}',
    },
  },
  reports: {
    title: 'Αναφορές',
    view: { aria: 'Προβολή', overview: 'Επισκόπηση', waiters: 'Ανά σερβιτόρο' },
    period: {
      aria: 'Περίοδος',
      today: 'Σήμερα', yesterday: 'Χθες', week: 'Αυτή την εβδομάδα', month: 'Αυτόν τον μήνα', custom: 'Ημερομηνίες',
      from: 'Από', to: 'Έως', apply: 'Εφαρμογή',
      // {label} is the API's own text for the period, {date} the day the measured part begins (dd/mm/yyyy).
      truncated: '{label} · μετρά από {date}',
      truncatedNote: 'Τα στοιχεία πριν από {date} δεν περιλαμβάνονται: οι παλιότερες παραγγελίες έχουν άλλη μορφή τιμών και δεν μπορούν να υπολογιστούν αξιόπιστα.',
    },
    menus: { aria: 'Μενού', all: 'Όλα τα μενού', printed: 'Μενού: {name}' },
    export: 'Εξαγωγή CSV',
    print: 'Εκτύπωση',
    loading: 'Φόρτωση αναφοράς…',
    failed: 'Δεν ήταν δυνατή η φόρτωση της αναφοράς',
    // The button beside `failed`: the owner's only way to ask again, since pressing the selected tab asks nothing.
    retry: 'Δοκιμάστε ξανά',
    empty: {
      period: 'Καμία παραγγελία · {period}',
      // A period before the cutoff answers zeroes by design, so "no orders" would be a lie about it. {year} is the
      // year of the cutoff (ReportPeriod::FORMAT_CHANGED_AT), never written here, so the copy cannot drift from it.
      unreportable: 'Η περίοδος είναι πριν από την αλλαγή στη μορφή των παραγγελιών ({year}) και δεν έχει αξιόπιστα στοιχεία. Δεν σημαίνει ότι δεν έγιναν παραγγελίες.',
      unreportableNoYear: 'Η περίοδος είναι πριν από την αλλαγή στη μορφή των παραγγελιών και δεν έχει αξιόπιστα στοιχεία. Δεν σημαίνει ότι δεν έγιναν παραγγελίες.',
    },
    // What delta() answers when there is nothing to compare with: a custom range, or a period with no predecessor.
    delta: { none: 'χωρίς σύγκριση' },
    // A count with its noun, for the strings that carry two of them. Pick the form with plural() on the raw number and
    // pass the formatted one as `n`: plural('reports.unit.guests', 1200, { n: count(1200) }) is "1.200 πελάτες".
    unit: {
      tables: { one: '{n} τραπέζι', other: '{n} τραπέζια' },
      guests: { one: '{n} πελάτης', other: '{n} πελάτες' },
    },
    kpi: {
      sales: 'Πωλήσεις',
      tables: 'Τραπέζια',
      avgPerTable: 'Μέσος όρος ανά τραπέζι',
      perGuest: 'Πωλήσεις ανά πελάτη',
      cancelled: 'Ακυρώσεις μετά την αποστολή',
      // Each subtitle names the population its figure is over: they are three different ones. avgPerTable and
      // perGuest are read with plural(), on the raw count of tables and of guests; {tables} and {guests} are the
      // formatted figures.
      sub: {
        // Sales are over every order, with a table or without: said, so that the card has a line when it has no comparison.
        sales: 'όλες οι παραγγελίες',
        tables: 'παραγγελίες με τραπέζι',
        avgPerTable: { one: 'σε {tables} τραπέζι με παραγγελία', other: 'σε {tables} τραπέζια με παραγγελία' },
        perGuest: {
          one: '{guests} πελάτης σε τραπέζι με φαγητό · {perTable} ανά τραπέζι',
          other: '{guests} πελάτες σε τραπέζια με φαγητό · {perTable} ανά τραπέζι',
        },
        cancelled: '{share} των πωλήσεων',
        cancelledOwn: '{share} των παραπάνω πωλήσεων',
      },
      perGuestHint: 'Πωλήσεις των τραπεζιών με φαγητό, διαιρεμένες με τους πελάτες τους. Τα τραπέζια μόνο με ποτά δεν μετράνε, ούτε οι παραγγελίες χωρίς τραπέζι. Η παλιά αναφορά διαιρεί τις συνολικές πωλήσεις με όλους τους πελάτες, γι\' αυτό βγάζει άλλο νούμερο.',
    },
    hours: {
      title: 'Πωλήσεις ανά ώρα',
      // A bucket is a total for a day or two, and a per-day average for a week or a month.
      noteTotal: 'Σύνολο ανά ώρα',
      noteAverage: 'Μέσος όρος ανά ώρα και ημέρα',
      // The bars' own group, named apart from the card that holds it: two landmarks of one name cannot be told apart.
      bars: 'Ράβδοι ανά ώρα',
      hour: '{h}:00',
      range: '{from} έως {to}, {sales}',
      // The same span without the figure: the status line's title, where the figure is the line beside it.
      span: '{from} έως {to}',
      // {tables} and {guests} are already counted out: plural('reports.unit.tables', n, { n: count(n) }).
      hover: '{sales} · {tables} · {guests}',
      // The same line on the busiest hour: {line} is the hover string.
      hoverPeak: '{line} · {peak}',
      // A figure that is not zero but would print as zero: "<€1", "<0,1". {value} is the smallest figure shown. The
      // category shares use it too ("<0,1%").
      lessThan: '<{value}',
      peak: 'η ώρα αιχμής',
      hint: 'Περάστε το ποντίκι πάνω από μια ώρα ή χρησιμοποιήστε τα βέλη',
      empty: 'Δεν υπάρχουν πωλήσεις ανά ώρα για αυτή την περίοδο',
      axisZero: '0',
      // The grid's guests follow the same covers rule as sales per guest.
      guestsNote: 'Στους πελάτες μετρούν μόνο τα τραπέζια με φαγητό',
    },
    categories: {
      title: 'Πωλήσεις ανά κατηγορία',
      // The API publishes every section; the screen shows seven and gathers the rest under this label.
      other: 'Όλα τα υπόλοιπα',
      empty: 'Δεν υπάρχουν πωλήσεις ανά κατηγορία',
    },
    waiters: {
      title: 'Σερβιτόροι',
      // The grid's own name, apart from the panel's (see hours.bars).
      table: 'Πίνακας σερβιτόρων',
      open: 'Ανά σερβιτόρο →',
      openAria: 'Άνοιγμα: {name}',
      columns: { waiter: 'Σερβιτόρος', tables: 'Τραπέζια', sales: 'Πωλήσεις', perTable: 'Ανά τραπέζι', perGuest: 'Ανά πελάτη', cancelled: 'Ακυρώσεις' },
      empty: 'Δεν υπάρχουν πωλήσεις σερβιτόρων για αυτή την περίοδο',
      // {tables} and {guests} are already counted out, as in hours.hover.
      sub: '{tables} · {guests}',
      pick: 'Επιλογή σερβιτόρου',
    },
    waiter: {
      // The name column: '' (the users row is gone) with an id is shown as #id; null is an order nobody keyed.
      deleted: 'Διαγραμμένος σερβιτόρος',
      nobody: 'Χωρίς σερβιτόρο',
      // A KPI of kind `share` is a share of the team; one of kind `average` is compared with the team's average.
      share: '{pct} της ομάδας',
      average: 'μέσος όρος της ομάδας {value}',
      shareOfWaiterSales: 'Μερίδιο επί των πωλήσεων των σερβιτόρων, όχι επί του συνόλου',
      team: 'ομάδα {value}',
      only: 'Μόνο {name} · {note}',
      select: 'Επιλέξτε σερβιτόρο για να δείτε τα στοιχεία',
      // The categories panel's note in the per-waiter view: its percentages are of the waiter's own sales.
      categoriesNote: 'ποσοστό επί των παραπάνω πωλήσεων',
      kpi: { sales: 'Πωλήσεις', tables: 'Τραπέζια', guests: 'Πελάτες', perTable: 'Πωλήσεις ανά τραπέζι', perGuest: 'Πωλήσεις ανά πελάτη', cancelled: 'Ακυρώσεις μετά την αποστολή' },
      sub: {
        guestsPerTable: '{n} ανά τραπέζι',
        // The population of a waiter's sales per guest, as the overview's card names it (the covers rule).
        perGuest: { one: '{guests} πελάτης σε τραπέζι με φαγητό', other: '{guests} πελάτες σε τραπέζια με φαγητό' },
      },
    },
    pace: {
      title: 'Ρυθμός εξυπηρέτησης',
      tableMinutes: 'Μέσος χρόνος τραπεζιού',
      itemsPerGuest: 'Είδη ανά πελάτη',
      drinksShare: 'Ποτά στις πωλήσεις',
      team: 'ομάδα {value}',
      // Only the table time is a sample: orders with no payment time cannot be measured.
      sample: { one: 'μετρήθηκε σε {n} τραπέζι', other: 'μετρήθηκε σε {n} τραπέζια' },
      teamSample: { one: 'ομάδα {n} τραπέζι', other: 'ομάδα {n} τραπέζια' },
      noSample: 'χωρίς μέτρηση',
    },
    cancellations: {
      title: 'Ακυρώσεις μετά την αποστολή',
      summary: '{count} · {amount}',
      count: { one: '{n} είδος', other: '{n} είδη' },
      // The group with an empty reason, which is a group like any other.
      noReason: 'Χωρίς αιτιολογία',
      // The scrolling list's own name: its section already carries the title.
      list: 'Λίστα ακυρώσεων',
      other: 'Όλα τα υπόλοιπα',
      // The API publishes the newest rows and the true total.
      capped: 'Εμφανίζονται τα {shown} πιο πρόσφατα από {total}',
      empty: 'Καμία ακύρωση σε αυτή την περίοδο',
      noItem: 'Άγνωστο είδος',
      noTable: 'Χωρίς τραπέζι',
    },
    openTables: {
      title: 'Ανοιχτά τραπέζια τώρα',
      // The tile counts open ORDERS, not tables: two open orders can share a table, and the rows under the tile are orders.
      open: 'Ανοιχτές παραγγελίες',
      onTables: 'Στα τραπέζια',
      guests: 'Πελάτες',
      // The live head count is a different measure from the overview's guests, which follow the covers rule.
      guestsNote: 'Όσοι κάθονται τώρα· δεν είναι το ίδιο μέτρο με τους πελάτες των πωλήσεων',
      // plural() on the raw head count; {guests} is the formatted one.
      sub: { one: '{guests} πελάτης · {waiter} · {elapsed}', other: '{guests} πελάτες · {waiter} · {elapsed}' },
      empty: 'Κανένα ανοιχτό τραπέζι αυτή τη στιγμή',
      noTable: 'Χωρίς τραπέζι',
      // Beside the title in one waiter's view, which already says "now": the panel is that waiter's tables only.
      only: 'Μόνο {name}',
    },
    elapsed: { minutes: '{m}λ', hours: '{h}ω {m}λ', days: '{d}ημ {h}ω' },
  },
  /**
   * The Printers page (spec 2026-10-30-printers-page-design 1.1-1.4, 1.7).
   *
   * Three strings here are deliberately NOT the design file's, and each has a test:
   *  - the status words are FOUR, never online/offline, because `neverSeen` is the true state of every printer on
   *    this install and "offline" would claim it had once been online;
   *  - `summary` counts those same four, because the design's "N printers · M online · K offline" re-introduces the
   *    binary the chip was fixed to avoid;
   *  - `test.queued` says the page went into the QUEUE, because a printer that never polls leaves it there for ever
   *    and "Test page sent to X" is the one thing nothing here can know.
   */
  printers: {
    title: 'Εκτυπωτές',
    intro: 'Κάθε εκτυπωτής στον οποίο μπορεί να στείλει η εφαρμογή.',
    add: 'Προσθήκη εκτυπωτή',
    refresh: 'Ανανέωση',
    empty: 'Δεν έχει καταγραφεί κανένας εκτυπωτής ακόμη.',
    // The header: the four states PrinterHealth answers, and only the ones that have printers in them.
    summary: {
      printers: { one: '{n} εκτυπωτής', other: '{n} εκτυπωτές' },
      seen: '{n} σε σύνδεση',
      notSeen: '{n} εκτός σύνδεσης',
      neverSeen: '{n} χωρίς καμία επικοινωνία',
      inactive: { one: '{n} ανενεργός', other: '{n} ανενεργοί' },
    },
    // PrinterHealth's four states, spelled as spec 1.2 spells them. A fifth label, or two of these collapsed into
    // one, is the anti-goal the whole chip exists to avoid.
    health: {
      seen: 'Σε σύνδεση',
      notSeen: 'Εκτός σύνδεσης',
      neverSeen: 'Καμία επικοινωνία',
      inactive: 'Ανενεργός',
    },
    // Shown on a card only for a printer that prints bills and receipts: the one thing about a printer's purpose that
    // changes what comes out of it. What prints where is the menu's to say, not this page's.
    receipt: 'Λογαριασμοί & αποδείξεις',
    grid: { connection: 'Σύνδεση', lastSeen: 'Τελευταία επικοινωνία', prints: 'Τυπώνει' },
    noAddress: 'Χωρίς διεύθυνση',
    noContact: '—',
    routes: { none: 'Δεν δρομολογείται τίποτα εδώ ακόμη', more: '+{n} ακόμη' },
    // The note under the grid. The device's own words come first; these are what there is to say when it gave none.
    // The design's "Not reachable at 192.168.1.23. Tickets for Grill go to Kitchen until it's back." is not here and
    // must not come back: the server never probes the address, and there is no fallback printer.
    note: {
      neverSeen: 'Δεν έχει επικοινωνήσει ποτέ με τον διακομιστή.',
      notSeen: 'Τελευταία επικοινωνία: {when}.',
      inactive: 'Είναι απενεργοποιημένος: δεν του στέλνονται δελτία παραγγελιών, λίστες αγορών ή προβλέψεις — η σελίδα δοκιμής όμως μπαίνει στην ουρά κανονικά.',
      // Only when the server is keyed AND the printer has never polled: a key missing from one device's two URLs
      // makes that printer read dead for ever and every test page for it sit queued, which nothing else here can
      // tell apart from a real outage.
      key: 'Ο διακομιστής ζητά κλειδί στις διευθύνσεις των εκτυπωτών. Αν λείπει από τις δύο διευθύνσεις της συσκευής, δεν θα επικοινωνήσει ποτέ και κάθε σελίδα δοκιμής θα μένει στην ουρά.',
    },
    // What the test page itself says on paper, drawn by the production composer.
    page: {
      title: 'ΣΕΛΙΔΑ ΔΟΚΙΜΗΣ',
      worked: 'Αν το διαβάζετε, ο εκτυπωτής δουλεύει.',
    },
    test: {
      button: 'Σελίδα δοκιμής',
      // Queued, which is all anything here knows.
      queued: 'Η σελίδα δοκιμής μπήκε στην ουρά και περιμένει να την πάρει ο εκτυπωτής «{name}».',
      failed: 'Δεν ήταν δυνατή η σύνθεση της σελίδας δοκιμής σε αυτό το πρόγραμμα περιήγησης.',
    },
    queue: {
      pending: { one: '{n} εκκρεμής εκτύπωση στην ουρά', other: '{n} εκκρεμείς εκτυπώσεις στην ουρά' },
      retryable: { one: '{n} αποτυχημένη εκτύπωση μπορεί να ξαναμπεί στην ουρά', other: '{n} αποτυχημένες εκτυπώσεις μπορούν να ξαναμπούν στην ουρά' },
      // The bare count, for the 409 that refuses a delete: the message says the sentence, these say the numbers.
      failed: { one: '{n} αποτυχημένη εκτύπωση', other: '{n} αποτυχημένες εκτυπώσεις' },
      stranded: { one: '{n} αποτυχημένη εκτύπωση είναι πολύ παλιά για να ξαναμπεί στην ουρά', other: '{n} αποτυχημένες εκτυπώσεις είναι πολύ παλιές για να ξαναμπούν στην ουρά' },
      retry: 'Δοκιμάστε ξανά',
      discard: 'Απόρριψη',
      link: 'Δείτε την ουρά',
      requeued: { one: '{n} εκτύπωση ξαναμπήκε στην ουρά', other: '{n} εκτυπώσεις ξαναμπήκαν στην ουρά' },
      requeuedNone: 'Καμία εκτύπωση δεν ήταν αρκετά πρόσφατη για να ξαναμπεί στην ουρά.',
      // Discard CANCELS the rows: they leave the queue but are kept (as cancelled) for a few days, so the dialog says
      // removed-from-the-queue and names the count, and never "deleted".
      confirmDiscard: {
        title: { one: 'Να αφαιρεθεί 1 αποτυχημένη εκτύπωση από την ουρά;', other: 'Να αφαιρεθούν {n} αποτυχημένες εκτυπώσεις από την ουρά;' },
        hint: 'Ακυρώνονται και δεν θα ξαναδοκιμαστούν· θα τις βρείτε για λίγες ημέρες στην Ουρά εκτύπωσης, ως ακυρωμένες.',
        yes: 'Ναι, αφαίρεση',
      },
      discarded: { one: '{n} εκτύπωση αφαιρέθηκε από την ουρά', other: '{n} εκτυπώσεις αφαιρέθηκαν από την ουρά' },
      discardedNone: 'Δεν υπήρχε καμία εκτύπωση για απόρριψη.',
    },
    drawer: {
      kickerNew: 'Νέος εκτυπωτής',
      kickerEdit: 'Επεξεργασία εκτυπωτή',
      titleNew: 'Νέος εκτυπωτής',
      name: 'Όνομα',
      nameHint: 'Το ίδιο όνομα πρέπει να είναι ρυθμισμένο στη συσκευή ως SDP ID.',
      active: 'Ενεργός',
      // Everything parking a printer stops, and the one thing it does not.
      //
      // THREE readers filter `isActive`, not one: the GraphQL `printers` query the waiter apps read
      // (`AdminQueryType.php:71`), the shopping list (`UpdateShoppingList.php:27`) and the predictions
      // (`Predict.php:55`). Naming only order tickets under-claims, which is the same defect as the "accepts no
      // new prints" this replaced, in the other direction -- and it contradicted the Λίστες αγορών row three
      // lines below, which used to promise those lists print here whatever the flag above says.
      //
      // The test page is the exception and has to be named: `Actions\Sdp` never checks `is_active`, so the
      // always-enabled Print test page button on this printer's card queues a job the device will collect.
      activeHint: 'Ένας ανενεργός εκτυπωτής κρατά το ιστορικό του, αλλά δεν του στέλνεται τίποτα: ούτε δελτία παραγγελιών, ούτε λίστες αγορών ή προβλέψεις. Μόνο η σελίδα δοκιμής μπαίνει κανονικά στην ουρά και θα τυπωθεί αν η συσκευή τη ζητήσει.',
      // The one flag another application reads and this drawer is now the only editor of. "Όσο είναι ενεργός",
      // because the readers of the flag filter `isActive` too and the toggle above can switch this off.
      receipt: 'Λογαριασμοί και αποδείξεις',
      receiptHint: 'Ο εκτυπωτής τυπώνει λογαριασμούς και αποδείξεις, και μόνο αυτός τυπώνει τιμές και σύνολο.',
      utility: 'Λίστες αγορών',
      utilityHint: 'Οι λίστες αγορών και οι προβλέψεις τυπώνονται σε αυτόν τον εκτυπωτή, όσο είναι ενεργός. Είναι ξεχωριστή ρύθμιση από τους λογαριασμούς.',
      type: 'Τύπος σύνδεσης',
      types: { server_direct_print: 'Server Direct Print', cloud_prnt: 'CloudPRNT' },
      typeNote: {
        server_direct_print: 'Ο διακομιστής στέλνει στη διεύθυνση της συσκευής, οπότε η διεύθυνση είναι υποχρεωτική.',
        cloud_prnt: 'Η συσκευή ρωτά τον διακομιστή μόνη της· η διεύθυνση είναι προαιρετική.',
      },
      address: 'Διεύθυνση',
      // `print_jobs.printer` holds the NAME and a device's SDP ID must equal it, so a rename that the device does not
      // follow is a printer that answers to nothing. Nothing here can reconfigure the device.
      rename: 'Η συσκευή πρέπει να ρυθμιστεί ξανά: το SDP ID της πρέπει να γίνει «{name}», αλλιώς δεν θα τυπώσει τίποτα.',
      remove: 'Αφαίρεση εκτυπωτή',
      confirm: {
        title: 'Αφαίρεση «{name}»;',
        // Ruling 28: how many categories print here, and what happens to the ones this is the only printer of. How
        // many of them that is exists only in the DELETE response, so it is not claimed here.
        routes: {
          one: 'Μία κατηγορία τυπώνει εδώ· αν είναι ο μόνος εκτυπωτής της, δεν θα τυπώνεται πουθενά μέχρι να τη δρομολογήσετε αλλού.',
          other: '{n} κατηγορίες τυπώνουν εδώ· όποια έχει μόνο αυτόν τον εκτυπωτή δεν θα τυπώνεται πουθενά μέχρι να τη δρομολογήσετε αλλού.',
        },
        none: 'Καμία κατηγορία δεν τυπώνει εδώ.',
        yes: 'Ναι, αφαίρεσέ τον',
      },
      save: 'Αποθήκευση',
      create: 'Προσθήκη εκτυπωτή',
    },
    toast: {
      added: 'Προστέθηκε · {name}',
      saved: 'Αποθηκεύτηκε · {name}',
      // The rename's queue move, which the owner would otherwise find out about from the kitchen.
      moved: { one: 'Αποθηκεύτηκε · {name} · 1 εκτύπωση στην ουρά μεταφέρθηκε στο νέο όνομα', other: 'Αποθηκεύτηκε · {name} · {n} εκτυπώσεις στην ουρά μεταφέρθηκαν στο νέο όνομα' },
      removed: 'Αφαιρέθηκε · {name}',
      // `orphanedCategories` from the DELETE response: the true number, which only the server has.
      removedOrphans: { one: 'Αφαιρέθηκε · {name} · 1 κατηγορία έμεινε χωρίς εκτυπωτή', other: 'Αφαιρέθηκε · {name} · {n} κατηγορίες έμειναν χωρίς εκτυπωτή' },
    },
  },
  printQueue: {
    title: 'Ουρά εκτύπωσης',
    chipsLabel: 'Φίλτρο ανά κατάσταση',
    today: 'Σήμερα',
    printerSettings: 'Ρυθμίσεις εκτυπωτών',
    // Printed and cancelled rows are kept seven days (spec 1.7); the footer states the rule.
    footNote: 'Οι εκτυπωμένες και οι ακυρωμένες εργασίες διατηρούνται για 7 ημέρες και μετά διαγράφονται.',
    // `counts.printed` is the 24-hour Printed chip, not a calendar day: the words say so.
    summary: {
      pending: { one: '{n} εργασία σε αναμονή', other: '{n} εργασίες σε αναμονή' },
      failed: { one: '{n} απέτυχε', other: '{n} απέτυχαν' },
      printed: { one: '{n} εκτυπώθηκε τις τελευταίες 24 ώρες', other: '{n} εκτυπώθηκαν τις τελευταίες 24 ώρες' },
    },
    chip: { pending: 'Σε αναμονή', failed: 'Απέτυχαν', printed: 'Εκτυπώθηκαν', cancelled: 'Ακυρώθηκαν', all: 'Όλες' },
    status: { pending: 'Σε αναμονή', printing: 'Τυπώνεται', failed: 'Απέτυχε', completed: 'Εκτυπώθηκε', cancelled: 'Ακυρώθηκε' },
    col: { job: 'Εργασία', printer: 'Εκτυπωτής', status: 'Κατάσταση', created: 'Δημιουργία' },
    rowsCount: { one: '{n} εργασία', other: '{n} εργασίες' },
    row: {
      // A job with no title (every job from before titles existed, and a stale client's): the printer and the id.
      untitled: '{printer} · #{id}',
      failedAgo: 'απέτυχε {when}',
    },
    printer: {
      notSeen: 'Ο εκτυπωτής δεν απαντά',
      neverSeen: 'Ο εκτυπωτής δεν έχει επικοινωνήσει ποτέ',
      inactive: '(ανενεργός)',
    },
    rel: {
      now: 'μόλις τώρα',
      minutes: { one: 'πριν από {n} λεπτό', other: 'πριν από {n} λεπτά' },
      hours: { one: 'πριν από {n} ώρα', other: 'πριν από {n} ώρες' },
      days: { one: 'πριν από {n} ημέρα', other: 'πριν από {n} ημέρες' },
    },
    live: {
      on: 'Σε λειτουργία · ανανέωση κάθε 5 δευτερόλεπτα',
      paused: 'Σε παύση από τις {time}',
      failing: 'Η λίστα δεν ανανεώνεται · δεν υπάρχει επικοινωνία με τον διακομιστή',
      pause: 'Παύση ανανέωσης',
      resume: 'Συνέχιση',
    },
    paused: {
      arrivals: {
        one: '{n} νέα εργασία από τις {time} — δεν εμφανίζεται. Η εκτύπωση συνεχίζεται κανονικά.',
        other: '{n} νέες εργασίες από τις {time} — δεν εμφανίζονται. Η εκτύπωση συνεχίζεται κανονικά.',
      },
      frozen: 'Η λίστα είναι παγωμένη από τις {time}. Η εκτύπωση συνεχίζεται κανονικά.',
      refreshOnce: 'Ανανέωση μία φορά',
      resume: 'Συνέχιση αυτόματης ανανέωσης',
    },
    failedBanner: {
      note: {
        one: '{n} εργασία απέτυχε. Δεν τυπώθηκε τίποτα — η παραγγελία βρίσκεται ακόμη στην εφαρμογή.',
        other: '{n} εργασίες απέτυχαν. Δεν τυπώθηκε τίποτα — οι παραγγελίες βρίσκονται ακόμη στην εφαρμογή.',
      },
      retryAll: 'Επανάληψη όλων',
    },
    action: {
      retry: 'Επανάληψη',
      cancel: 'Ακύρωση',
      cancelInFlight: 'Η εργασία τυπώνεται αυτή τη στιγμή — δοκιμάστε ξανά σε ένα λεπτό.',
    },
    empty: {
      pending: { title: 'Δεν περιμένει τίποτα να τυπωθεί', note: 'Κάθε εισιτήριο έχει φτάσει στον εκτυπωτή του.' },
      other: { title: 'Καμία εργασία εδώ', note: 'Δοκιμάστε άλλη κατάσταση από τις παραπάνω.' },
    },
    clear: {
      button: 'Καθαρισμός εκτυπωμένων',
      title: 'Καθαρισμός εκτυπωμένων εργασιών',
      body: {
        one: 'Θα διαγραφεί {n} εκτυπωμένη εργασία από τον πίνακα — όχι μόνο όσες φαίνονται στη λίστα. Η ενέργεια δεν αναιρείται.',
        other: 'Θα διαγραφούν {n} εκτυπωμένες εργασίες από τον πίνακα — όχι μόνο όσες φαίνονται στη λίστα. Η ενέργεια δεν αναιρείται.',
      },
      confirm: 'Διαγραφή',
    },
    toast: {
      retried: 'Η εργασία #{id} στάλθηκε ξανά',
      cancelled: 'Η εργασία #{id} ακυρώθηκε',
      retriedNone: 'Καμία εργασία δεν στάλθηκε ξανά',
      retriedAll: { one: '{n} εργασία στάλθηκε ξανά', other: '{n} εργασίες στάλθηκαν ξανά' },
      skipped: { one: '{n} δεν μπορεί (παλιά — ακυρώστε την)', other: '{n} δεν μπορούν (παλιές — ακυρώστε τις)' },
      cleared: { one: 'Διαγράφηκε {n} εκτυπωμένη εργασία', other: 'Διαγράφηκαν {n} εκτυπωμένες εργασίες' },
      clearedNone: 'Δεν υπήρχε τίποτα για διαγραφή',
    },
  },
}
