<script setup lang="ts">
import ResponsivePanel from '@/shared/ResponsivePanel.vue';
import AppSelect from '@/shared/AppSelect.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Play, Share2 } from '@lucide/vue';
import AppShell from '@/shared/AppShell.vue';
import SheetViewport from '@/shared/SheetViewport.vue';
import PdfDownloadLink from '@/shared/PdfDownloadLink.vue';
import { api } from '@/shared/api';
import PracticeShareDialog from '../components/PracticeShareDialog.vue';
import PracticeLaunchDialog from '../components/PracticeLaunchDialog.vue';
import PracticeSequenceList from '../components/PracticeSequenceList.vue';
import { cellFilled, type Practice } from '../types';
const props = withDefaults(
  defineProps<{ documentId: string; printMode?: boolean; sheetSettings?: boolean }>(),
  { printMode: false, sheetSettings: false },
);
const practice = ref<Practice | null>(null),
  loading = ref(true),
  error = ref(''),
  sheetError = ref(''),
  sheetAttempt = ref(0),
  printReady = ref(false),
  preset = ref<'clean' | 'names' | 'teach'>('clean'),
  showNames = ref(false),
  orientation = ref<'portrait' | 'landscape'>('landscape'),
  preferenceRevision = ref<number | null>(null),
  preferencesLoading = ref(true),
  preferencesError = ref(''),
  preferencesMessage = ref(''),
  sharing = ref(false),
  launching = ref(false),
  frame = ref<HTMLIFrameElement | null>(null),
  frameHeight = ref(650);
const phoneMedia = window.matchMedia('(max-width: 760px)');
const phone = ref(phoneMedia.matches);
const phoneSheet = ref(props.sheetSettings);
const initiallyOpenSheetSettings = ref(props.sheetSettings);
const settingsPanel = ref<HTMLElement | null>(null);
watch(settingsPanel, (panel) => {
  if (props.sheetSettings && !phone.value) panel?.focus();
});
const showSheet = computed(() => props.printMode || !phone.value || phoneSheet.value);
const canLaunch = computed(
  () =>
    practice.value?.kind === 'practice' &&
    !practice.value.archived_at &&
    practice.value.blocks.some((block) => block.rows.some((row) => row.cells.some(cellFilled))),
);
function syncPhone() {
  phone.value = phoneMedia.matches;
}
function showSequence() {
  phoneSheet.value = false;
  initiallyOpenSheetSettings.value = false;
}
const options = computed(
  () =>
    new URLSearchParams({
      preset: preset.value,
      show_names: showNames.value ? '1' : '0',
      orientation: orientation.value,
    }),
);
const sheetUrl = computed(() => `/api/practices/${props.documentId}/sheet?${options.value}`);
const pdfUrl = computed(() => `/api/practices/${props.documentId}/pdf?${options.value}`);
let autoPrinted = false,
  preparation = 0;
watch([preset, showNames, orientation, showSheet], () => {
  preparation++;
  printReady.value = false;
  sheetError.value = '';
});
function choosePreset() {
  showNames.value = preset.value !== 'clean';
}
async function load() {
  loading.value = true;
  error.value = '';
  try {
    practice.value = (await api<{ data: Practice }>(`/api/practices/${props.documentId}`)).data;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось открыть практику.';
  } finally {
    loading.value = false;
  }
}
async function loadPreferences() {
  const initialOptions = options.value.toString();
  preferencesLoading.value = true;
  preferencesError.value = '';
  try {
    const preferences = await api<{
      data: {
        revision: number | null;
        preferences: {
          preset: 'clean' | 'names' | 'teach';
          show_names: boolean;
          orientation: 'portrait' | 'landscape';
        };
      };
    }>('/api/practice-output-preferences');
    preferenceRevision.value = preferences.data.revision;
    if (options.value.toString() === initialOptions) {
      preset.value = preferences.data.preferences.preset;
      showNames.value = preferences.data.preferences.show_names;
      orientation.value = preferences.data.preferences.orientation;
    }
  } catch {
    preferencesError.value = 'Не удалось загрузить сохранённые настройки листа.';
  } finally {
    preferencesLoading.value = false;
  }
}
async function loadedSheet() {
  const version = ++preparation;
  printReady.value = false;
  sheetError.value = '';
  try {
    const content = frame.value?.contentDocument;
    if (!content || content.querySelector('h1')?.textContent !== practice.value?.title)
      throw new Error('Не удалось загрузить полный лист. Обновите страницу.');
    await content.fonts.ready;
    const images = Array.from(content.images);
    const results = await Promise.all(
      images.map(
        (image) =>
          new Promise<boolean>((resolve) => {
            if (image.complete) {
              resolve(image.naturalWidth > 0);
              return;
            }
            const timer = setTimeout(() => resolve(false), 25000);
            image.addEventListener(
              'load',
              () => {
                clearTimeout(timer);
                resolve(image.naturalWidth > 0);
              },
              { once: true },
            );
            image.addEventListener(
              'error',
              () => {
                clearTimeout(timer);
                resolve(false);
              },
              { once: true },
            );
          }),
      ),
    );
    if (version !== preparation) return;
    if (results.some((value) => !value))
      throw new Error('Не все изображения загрузились. Повторите подготовку листа.');
    frameHeight.value = Math.max(500, content.documentElement.scrollHeight + 30);
    printReady.value = true;
    if (props.printMode && !autoPrinted) {
      autoPrinted = true;
      printSheet();
    }
  } catch (e) {
    if (version === preparation)
      sheetError.value = e instanceof Error ? e.message : 'Не удалось подготовить лист.';
  }
}
function reloadSheet() {
  preparation++;
  sheetError.value = '';
  printReady.value = false;
  sheetAttempt.value++;
}
function printSheet() {
  if (!printReady.value) return;
  frame.value?.contentWindow?.focus();
  frame.value?.contentWindow?.print();
}
async function savePreferences() {
  preferencesMessage.value = '';
  try {
    const result = await api<{ data: { revision: number } }>('/api/practice-output-preferences', {
      method: 'PUT',
      body: JSON.stringify({
        preset: preset.value,
        show_names: showNames.value,
        orientation: orientation.value,
        expected_revision: preferenceRevision.value,
      }),
    });
    preferenceRevision.value = result.data.revision;
    preferencesMessage.value = 'Настройки листа сохранены для вашего кабинета.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось сохранить настройки.';
  }
}
onMounted(() => {
  phoneMedia.addEventListener('change', syncPhone);
  void load();
  void loadPreferences();
});
onBeforeUnmount(() => phoneMedia.removeEventListener('change', syncPhone));
</script>
<template>
  <Head :title="practice ? `${practice.title} — готовый лист` : 'Лист практики'" />
  <AppShell
    section="practices"
    wide
    :breadcrumbs="[
      { label: 'Практики', href: '/practices' },
      { label: practice?.title || 'Практика', href: `/practices/${documentId}/edit` },
      { label: printMode ? 'Печать' : 'Готовый лист' },
    ]"
  >
    <header class="page-header">
      <div>
        <Link class="btn btn-ghost" :href="`/practices/${documentId}/edit`">К редактированию</Link>
        <h1 class="page-title">Готовый лист</h1>
        <p v-if="practice" class="page-description">{{ practice.title }}</p>
      </div>
      <div class="output-actions">
        <button
          v-if="canLaunch && !printMode"
          class="btn btn-primary"
          type="button"
          @click="launching = true"
        >
          <Play :size="17" />Начать
        </button>
        <button v-if="showSheet" class="btn btn-secondary" :disabled="!printReady" @click="printSheet">
          <span class="print-desktop-label">Печать / PDF браузера</span
          ><span class="print-phone-label">Печать</span></button
        ><PdfDownloadLink
          class="btn btn-secondary"
          :href="pdfUrl"
          :title="practice?.title || 'Практика'"
          :disabled="!practice"
          native-download
          >Скачать PDF</PdfDownloadLink
        ><button class="btn btn-secondary" type="button" :disabled="!practice" @click="sharing = true">
          <Share2 :size="17" />Поделиться
        </button>
        <ResponsivePanel title="Действия с листом" label="Ещё">
          <a class="btn btn-secondary" :href="`/api/practices/${documentId}/bundle`"
            >Файл для переноса в RibkaYoga</a
          >
        </ResponsivePanel>
      </div>
    </header>
    <p v-if="error" class="error-banner" role="alert">
      {{ error }} <button class="btn btn-ghost" @click="load">Повторить</button>
    </p>
    <p v-if="loading" class="muted" role="status">Открываем лист…</p>
    <div v-if="practice && phone && !printMode" class="output-modes" role="group" aria-label="Вид практики">
      <button class="btn btn-ghost" type="button" :aria-pressed="!phoneSheet" @click="showSequence">
        Последовательность
      </button>
      <button class="btn btn-ghost" type="button" :aria-pressed="phoneSheet" @click="phoneSheet = true">
        Лист A4
      </button>
    </div>
    <div v-if="practice && showSheet" class="output-settings-toggle">
      <ResponsivePanel
        title="Вид готового листа"
        label="Настройки листа"
        :initially-open="initiallyOpenSheetSettings"
      >
        <div
          ref="settingsPanel"
          class="card output-settings"
          role="group"
          aria-label="Вид готового листа"
          tabindex="-1"
        >
          <label class="field"
            ><span class="label">Преднастройка</span
            ><AppSelect v-model="preset" class="select" @change="choosePreset">
              <option value="clean">Чистый лист</option>
              <option value="names">С названиями</option>
              <option value="teach">Для проведения</option>
            </AppSelect></label
          ><label class="field"
            ><span class="label">Ориентация A4</span
            ><AppSelect v-model="orientation" class="select">
              <option value="landscape">Альбомная</option>
              <option value="portrait">Книжная</option>
            </AppSelect></label
          ><label class="check-label"
            ><input v-model="showNames" type="checkbox" :disabled="preset === 'clean'" />Названия асан</label
          ><button
            class="btn btn-ghost"
            :disabled="preferencesLoading || !!preferencesError"
            @click="savePreferences"
          >
            Запомнить настройки</button
          ><span class="muted" role="status">{{ printReady ? 'Лист готов' : 'Загружаем рисунки…' }}</span>
          <p v-if="preferencesError" class="muted" role="status">
            {{ preferencesError }}
            <button class="btn btn-ghost" type="button" @click="loadPreferences">Повторить</button>
          </p>
        </div>
      </ResponsivePanel>
    </div>
    <p v-if="preferencesMessage" class="success-banner" role="status">{{ preferencesMessage }}</p>
    <p v-if="showSheet && sheetError" class="error-banner" role="alert">
      {{ sheetError }} <button class="btn btn-ghost" @click="reloadSheet">Повторить</button>
    </p>
    <div v-if="practice && showSheet && (!printMode || !preferencesLoading)" class="sheet-region">
      <SheetViewport :width="orientation === 'landscape' ? 1050 : 730" :height="frameHeight">
        <iframe
          ref="frame"
          :key="`${sheetUrl}:${sheetAttempt}`"
          :src="sheetUrl"
          class="sheet-frame"
          :class="orientation"
          :style="{ height: `${frameHeight}px` }"
          title="Готовый лист практики"
          sandbox="allow-same-origin allow-modals"
          @load="loadedSheet"
        />
      </SheetViewport>
    </div>
    <PracticeSequenceList v-else-if="practice && !showSheet" :practice="practice" />
    <p v-if="practice && showSheet" class="muted output-hint">
      «Весь лист» подстраивает просмотр под экран, «100%» позволяет рассмотреть детали с прокруткой. Просмотр
      и скачиваемый PDF используют один макет; исходные изображения остаются в базе.
    </p>
    <PracticeShareDialog
      v-if="practice"
      :open="sharing"
      :document-id="documentId"
      :title="practice.title"
      :revision="practice.revision"
      :show-names="showNames"
      :orientation="orientation"
      @close="sharing = false"
    />
    <PracticeLaunchDialog :practice="launching ? practice : null" @close="launching = false" />
  </AppShell>
</template>
<style scoped>
.print-phone-label {
  display: none;
}
.output-settings-toggle {
  display: contents;
}
.output-actions,
.output-settings {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.page-header > div:first-child {
  flex: 1 1 260px;
  min-width: 0;
}
.page-header .page-title {
  margin-top: 12px;
  color: #203d2c;
  overflow-wrap: anywhere;
}
.page-header .page-description {
  overflow-wrap: anywhere;
}
.output-actions {
  justify-content: flex-end;
}
.output-settings {
  align-items: flex-end;
  margin: var(--section-gap) 0;
  padding: var(--panel-padding);
  gap: 20px;
  background: linear-gradient(155deg, #fff, #f7f9f3);
}
.output-settings .field {
  flex: 1 1 180px;
  max-width: 260px;
  min-width: 0;
}
.output-settings .check-label {
  min-height: var(--control-height);
}
.output-settings > .muted {
  flex-basis: 100%;
  font-size: 13px;
}
.sheet-region {
  overflow: auto;
  background: var(--surface);
  border: 1px solid var(--line);
  border-radius: var(--panel-radius);
  padding: var(--panel-padding);
  box-shadow: var(--panel-shadow);
  min-width: 0;
}
.sheet-frame {
  display: block;
  border: 0;
  width: 100%;
  background: #fff;
}
.sheet-frame.landscape {
  min-width: 1050px;
}
.sheet-frame.portrait {
  min-width: 730px;
}
.output-hint {
  margin-top: 16px;
  font-size: 13px;
  line-height: 1.65;
}
.output-modes {
  display: grid;
  grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
  gap: 4px;
  margin: 0 0 16px;
  padding: 4px;
  background: var(--surface);
  border: 1px solid var(--line);
  border-radius: var(--panel-radius);
}
.output-modes button[aria-pressed='true'] {
  color: var(--accent-dark);
  background: var(--accent-soft);
}
@media screen and (max-width: 760px) {
  .print-desktop-label {
    display: none;
  }
  .print-phone-label {
    display: inline;
  }
  .output-settings-toggle {
    display: block;
    margin-bottom: 18px;
  }
  .output-settings-toggle :deep(.responsive-panel-trigger) {
    width: 100%;
  }
  .output-actions > .btn {
    font-size: 14px;
    padding-inline: 12px;
  }
}
@media (max-width: 700px) {
  .output-actions {
    justify-content: flex-start;
    width: 100%;
  }
  .output-actions .btn {
    flex: 1 1 auto;
    white-space: normal;
  }
  .output-settings .field {
    max-width: none;
  }
}
</style>
