<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoRadioCard, BoSegmented, BoToggleRow, BoConfirmInline } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'

/**
 * Add or edit one printer (spec 2026-10-30-printers-page-design 1.4, and the exclusions of 0.2).
 *
 * **Name, role, active, shopping lists, connection type, address, Remove — and nothing else.** No paper width, no beep and no model:
 * nothing in this system reads any of the three (`receipt-canvas.js` has `W = 576` baked in, the buzzer is an ePOS
 * instruction the composer would have to emit, and the design has no model input anywhere). A control that does not
 * do what it says is worse than a missing control, because the owner changes it, believes it took effect, and finds
 * out from paper.
 *
 * The field ORDER follows the API's: the role's boolean is written before the role (`PrinterInput::applyRole()`,
 * where `setRole()` reads `isReceiptPrinter` to normalise what it stores), so the drawer asks for the role, then the
 * active flag, then the transport.
 */
const props = defineProps({
  /** The printer being edited, or null for a new one. */
  printer: { type: Object, default: null },
  busy: { type: Boolean, default: false },
  /** (id, body) => Promise<{ok, status?, message?, fields?}> */
  onSave: { type: Function, required: true },
  /** (body) => Promise<{ok, …}> */
  onCreate: { type: Function, required: true },
  /** (id) => Promise<{ok, status?, message?, fields?}> */
  onRemove: { type: Function, required: true },
})
const emit = defineEmits(['close'])

/** The queue, where a delete refused over pending or failed jobs sends the owner. */
const QUEUE_PATH = '/admin/print-jobs'

const ROLES = ['kitchen', 'bar', 'bill']
const TYPES = ['server_direct_print', 'cloud_prnt']

const roleOptions = ROLES.map((id) => ({ id, title: t(`printers.role.${id}`) }))
const typeOptions = TYPES.map((id) => ({ id, label: t(`printers.drawer.types.${id}`) }))

const form = ref(blank())
const errors = ref({})
const refusal = ref('')
const confirming = ref(false)
const blocked = ref(null)

function blank() {
  const p = props.printer
  return {
    name: p ? p.name : '',
    // `kitchen` by default, as `PrinterInput::create()` defaults it: the role the migration gave every existing
    // printer, and the one that means "prints the food it is routed".
    role: p ? p.role : 'kitchen',
    isActive: p ? p.isActive : true,
    // A real flag another application reads, not a second spelling of the role: `update_printer.twig` was its only
    // editor and this sub-project retired that form, so without this the shopping list's printer would be frozen in
    // the database (spec 1.1). Defaulted off on a new printer, exactly as `PrinterInput::create()` defaults it.
    isUtilityPrinter: p ? !!p.isUtilityPrinter : false,
    printerType: p ? p.printerType : 'server_direct_print',
    printerAddress: p ? p.printerAddress || '' : '',
  }
}

watch(() => (props.printer ? props.printer.id : null), () => {
  form.value = blank()
  errors.value = {}
  refusal.value = ''
  confirming.value = false
  blocked.value = null
})

const isNew = computed(() => props.printer === null)
const name = computed(() => form.value.name.trim())
const title = computed(() => (isNew.value ? t('printers.drawer.titleNew') : props.printer.name))
const kicker = computed(() => t(isNew.value ? 'printers.drawer.kickerNew' : 'printers.drawer.kickerEdit'))
const typeNote = computed(() => t(`printers.drawer.typeNote.${form.value.printerType}`))

/**
 * The role note, keyed on the radio the owner is looking at rather than on the role the printer arrived with.
 *
 * Kitchen versus bar really does change nothing but how this page groups printers. **`bill` is not like that:** it
 * writes `is_receipt_printer` (`PrinterInput::applyRole()`), and `public/assets/js/receipt-canvas.js` branches on
 * that flag at `:106`, `:119` and `:165` for which order entries print, whether prices print and whether a total
 * prints. So the sentence that is true of two of the three roles is false of the third — and this is the drawer,
 * where the radio actually is. The card gets this right; saying the card's OTHER sentence here told the owner the
 * role changes nothing at the exact moment they selected the one role that does.
 */
const roleNote = computed(() => t(form.value.role === 'bill' ? 'printers.role.billNote' : 'printers.role.note'))

/**
 * The rename warning, live, before the save and not after it.
 *
 * `print_jobs.printer` holds the printer's NAME, and a device's SDP `ID` must equal that name for `/printers/sdp` to
 * recognise it at all. The server moves the queue onto the new name in the same transaction; what it cannot do is
 * reconfigure the device, so the owner has to, and has to be told the exact value before agreeing to it.
 */
const renameWarning = computed(() =>
  !isNew.value && name.value !== '' && name.value !== props.printer.name
    ? t('printers.drawer.rename', { name: name.value })
    : null
)

/**
 * How many categories print here, from the payload's own `routeCount` — the number of `menu_items_printers`
 * categories the serializer counted, for every role.
 *
 * **Not `routeNames.length`.** For a `bill` printer that list is the serializer's fixed bill line
 * (`PrinterSerializer::BILL_ROUTE_LABEL`) and not a category at all, so counting it over-claims; excluding `bill`
 * from the count instead made the same dialog UNDER-claim, and said "no category prints here" about the live
 * `Receipts` printer, which routes one — the DELETE then cleared that route and reported `clearedRoutes: 1`. A
 * destructive confirmation must not misstate the cost in either direction, so the honest number is published beside
 * the names rather than inferred from them.
 *
 * How many of those categories this is the only printer OF is still deliberately not claimed here. That number
 * exists only in the DELETE response, and a destructive dialog is the one place a rounded-up number does real harm.
 */
const routeCount = computed(() => (props.printer ? Number(props.printer.routeCount || 0) : 0))

const confirmHint = computed(() =>
  routeCount.value > 0 ? plural('printers.drawer.confirm.routes', routeCount.value) : t('printers.drawer.confirm.none')
)

const blockedCounts = computed(() => {
  const fields = (blocked.value && blocked.value.fields) || {}
  const pending = Number(fields.pending || 0)
  const failed = Number(fields.failed || 0)

  return `${plural('printers.queue.pending', pending)} · ${plural('printers.queue.failed', failed)}`
})

function took(result) {
  if (result.ok) {
    emit('close')
    return
  }
  // A 422 names its fields and a 409 does not; whatever names none is shown at the foot of the drawer rather than
  // nowhere.
  errors.value = result.fields || {}
  refusal.value = Object.keys(errors.value).length === 0 ? result.message || '' : ''
}

async function submit() {
  errors.value = {}
  refusal.value = ''
  // Every field, every time: `PrinterInput` takes a partial body, and a drawer that sent only what it thought had
  // changed would be a second opinion about what changed.
  const body = {
    name: name.value,
    role: form.value.role,
    isActive: form.value.isActive,
    isUtilityPrinter: form.value.isUtilityPrinter,
    printerType: form.value.printerType,
    printerAddress: form.value.printerAddress.trim(),
  }

  took(isNew.value ? await props.onCreate(body) : await props.onSave(props.printer.id, body))
}

async function confirmRemove() {
  blocked.value = null
  const result = await props.onRemove(props.printer.id)
  if (result.ok) {
    emit('close')
    return
  }
  confirming.value = false
  blocked.value = result
}
</script>

<template>
  <BoDrawer :open="true" :title="title" :kicker="kicker" @close="emit('close')">
    <div data-field="name">
      <BoField :label="t('printers.drawer.name')" :hint="t('printers.drawer.nameHint')" :error="errors.name || ''" for="printer-name">
        <input id="printer-name" v-model="form.name" data-test="name" class="bo-input bo-input--strong" maxlength="64">
      </BoField>
      <p v-if="renameWarning" class="bo-printer__warning" data-test="rename-warning">{{ renameWarning }}</p>
    </div>

    <!-- `.bo-printer__role-form`, not the Staff page's `.bo-role-form`: that class is the role add/edit form of
         `sections/staff/RolesPanel.vue`, and borrowing it meant a Staff restyle silently moved this drawer. -->
    <fieldset data-field="role" class="bo-printer__role-form">
      <legend class="bo-field__label">{{ t('printers.role.legend') }}</legend>
      <BoRadioCard v-model="form.role" name="printer-role" :options="roleOptions" />
      <!-- Said in the drawer as well as on the card: this is where the owner is about to change it. Keyed on the
           SELECTION, because `bill` is the one role that changes what comes out of the device. -->
      <p class="bo-printer__role-note" data-test="role-note">{{ roleNote }}</p>
    </fieldset>

    <div data-field="active">
      <BoToggleRow v-model="form.isActive" :title="t('printers.drawer.active')" :description="t('printers.drawer.activeHint')" />
    </div>

    <div data-field="utility">
      <BoToggleRow v-model="form.isUtilityPrinter" :title="t('printers.drawer.utility')" :description="t('printers.drawer.utilityHint')" />
    </div>

    <div data-field="type">
      <BoField :label="t('printers.drawer.type')" :hint="typeNote" :error="errors.printerType || ''">
        <BoSegmented v-model="form.printerType" :options="typeOptions" />
      </BoField>
    </div>

    <div data-field="address">
      <BoField :label="t('printers.drawer.address')" :error="errors.printerAddress || ''" for="printer-address">
        <input id="printer-address" v-model="form.printerAddress" data-test="address" class="bo-input bo-mono" maxlength="64">
      </BoField>
    </div>

    <div v-if="!isNew" class="bo-printer__remove">
      <BoConfirmInline
        v-if="confirming"
        data-test="confirm-remove"
        :title="t('printers.drawer.confirm.title', { name: printer.name })"
        :hint="confirmHint"
        :confirm-label="t('printers.drawer.confirm.yes')"
        :keep-label="t('common.keep')"
        :busy="busy"
        @confirm="confirmRemove"
        @keep="confirming = false"
      />
      <div v-else-if="blocked" class="bo-confirm" data-test="delete-blocked">
        <span class="bo-confirm__title">{{ blocked.message }}</span>
        <span class="bo-confirm__hint" data-test="blocked-counts">{{ blockedCounts }}</span>
        <div class="bo-confirm__actions">
          <a class="bo-btn bo-btn--outline" :href="QUEUE_PATH">{{ t('printers.queue.link') }}</a>
          <button type="button" class="bo-btn bo-btn--ghost" @click="blocked = null">{{ t('common.ok') }}</button>
        </div>
      </div>
      <button v-else type="button" class="bo-btn bo-btn--danger-outline" data-test="remove" :disabled="busy" @click="confirming = true">
        {{ t('printers.drawer.remove') }}
      </button>
    </div>

    <template #footer>
      <!-- `.bo-printer__refusal`, not `.bo-drawer__refusal`: that one looks like a BoDrawer class and is not. Its
           only rule lives in the Staff block, put there for `sections/staff/PersonDrawer.vue`, and `BoDrawer.vue`
           never names it -- so it is a Staff class squatting in a shared component's prefix, which is why no list
           of section namespaces could have caught the borrow. -->
      <span v-if="refusal" class="bo-printer__refusal bo-error" data-test="refusal">{{ refusal }}</span>
      <span class="bo-drawer__footer-hint" />
      <button type="button" class="bo-btn bo-btn--outline" data-test="cancel" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="busy || name === ''" @click="submit">
        {{ t(isNew ? 'printers.drawer.create' : 'printers.drawer.save') }}
      </button>
    </template>
  </BoDrawer>
</template>
