<script setup lang="ts">
import AppSelect from '@/shared/AppSelect.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import {
  Search,
  Library,
  ChevronLeft,
  ChevronRight,
  RefreshCw,
  X,
  SlidersHorizontal,
  GripVertical,
} from '@lucide/vue';
import { uiPreferencesKey, readUiPreferences } from '@/shared/uiPreferences';
import { api } from '@/shared/api';
import { asanaVariantLabel, type Asana, type Collection, type Page } from '@/modules/catalog/types';
import FacetFilters from '@/modules/catalog/components/FacetFilters.vue';
import { dimensions, emptyFilters, setFilterParams } from '@/modules/catalog/facets';
import { useCatalogUpdates } from '@/modules/catalog/useCatalogUpdates';
import { usePaletteDrag, type PaletteDragPoint } from '../composables/usePaletteDrag';
const props = defineProps<{
  documentId: string;
  active: boolean;
  mobileOpen: boolean;
  disabled?: boolean;
  embedded?: boolean;
  continuous?: boolean;
}>();
const emit = defineEmits<{
  select: [card: Asana];
  close: [];
  dragMove: [point: PaletteDragPoint];
  dragDrop: [card: Asana, point: PaletteDragPoint];
  dragEnd: [];
}>();
const pointerDrag = usePaletteDrag({
  enabled: () => !props.disabled && !props.embedded,
  move: (point) => emit('dragMove', point),
  drop: (card, point) => emit('dragDrop', card, point),
  end: () => emit('dragEnd'),
});
const dragPreview = pointerDrag.preview;
const previewStyle = computed(() =>
  dragPreview.value
    ? {
        left: `${Math.max(8, Math.min(dragPreview.value.x + 16, window.innerWidth - 140))}px`,
        top: `${Math.max(8, Math.min(dragPreview.value.y + 16, window.innerHeight - 138))}px`,
      }
    : {},
);
function selectCard(event: MouseEvent, card: Asana) {
  if (pointerDrag.allowClick(event) && !props.disabled && !card.archived_at) emit('select', card);
}
watch(
  () => props.disabled,
  (value) => {
    if (value) pointerDrag.cancel();
  },
);
const pageProps = usePage();
const sourceInputId = useId();
const searchInput = ref<HTMLInputElement | null>(null);
const facetControl = ref<InstanceType<typeof FacetFilters> | null>(null);
const key = `ribka:palette:${(pageProps.props.auth as { user?: { id: number } })?.user?.id}:${props.documentId}`;
const filters = ref(emptyFilters());
const query = ref(''),
  source = ref('all'),
  sort = ref('name_asc'),
  page = ref(1);
const cards = ref<Asana[]>([]),
  collections = ref<Collection[]>([]);
const loading = ref(true),
  loadingMore = ref(false),
  error = ref(''),
  total = ref(0),
  archiveUrl = ref(''),
  lastPage = ref(1);
let timer: ReturnType<typeof setTimeout> | undefined;
let request: AbortController | undefined;
let alive = true;
const context = useCatalogUpdates(
  () => {
    if (source.value === 'personal' && context.value?.personal_workspace_id == null) {
      source.value = 'all';
    }
    if (timer === undefined) void loadResults(true);
  },
  () => !props.disabled && !dragPreview.value,
);
const library = computed(() =>
  source.value === 'common' || source.value === 'personal' ? source.value : 'all',
);
const collection = computed(() => (['all', 'common', 'personal'].includes(source.value) ? '' : source.value));
const title = computed(() =>
  source.value === 'all'
    ? 'Все асаны'
    : source.value === 'common'
      ? 'Общие асаны'
      : source.value === 'personal'
        ? 'Мои асаны'
        : collections.value.find((item) => item.id === source.value)?.name || 'Подборка',
);
const activeFilterCount = computed(
  () =>
    filters.value.categories.length +
    dimensions.reduce((count, dimension) => count + filters.value[dimension].length, 0) +
    Number(filters.value.favorite) +
    Number(filters.value.unclassified) +
    Number(!!filters.value.has_bind) +
    Number(!!filters.value.equipment),
);
const hasSearchFilter = computed(
  () => !!query.value || JSON.stringify(filters.value) !== JSON.stringify(emptyFilters()),
);
function remember() {
  if (!readUiPreferences(uiPreferencesKey(pageProps.props.auth)).rememberFilters) return;
  try {
    localStorage.setItem(key, JSON.stringify({ source: source.value }));
  } catch {
    /* Optional UI preference. */
  }
}
function load() {
  return loadResults(false);
}
async function loadResults(quiet: boolean) {
  if (!alive) return;
  clearTimeout(timer);
  timer = undefined;
  request?.abort();
  const current = new AbortController();
  request = current;
  const keepResults = quiet && cards.value.length > 0;
  loading.value = !keepResults;
  loadingMore.value = false;
  error.value = '';
  const search = new URLSearchParams({
    library: library.value,
    q: query.value,
    sort: sort.value,
    per_page: props.continuous ? '96' : '24',
    archive: 'active',
  });
  if (collection.value) search.set('collection', collection.value);
  setFilterParams(search, filters.value);
  try {
    const found = new Map<string, Asana>();
    let nextPage = props.continuous ? 1 : page.value;
    do {
      search.set('page', String(nextPage));
      const result = await api<Page<Asana>>(`/api/asanas?${search}`, { signal: current.signal });
      if (current.signal.aborted) return;
      for (const card of result.data) found.set(card.id, card);
      total.value = result.total;
      archiveUrl.value = result.archive_library
        ? '/library?' +
          new URLSearchParams({ library: result.archive_library, archive: 'archived', q: query.value })
        : '';
      lastPage.value = result.last_page;
      nextPage++;
      loadingMore.value = !!props.continuous && nextPage <= result.last_page;
      if (!keepResults || !loadingMore.value) cards.value = [...found.values()];
      loading.value = false;
    } while (loadingMore.value);
  } catch (e) {
    if (!current.signal.aborted) {
      if (loading.value) cards.value = [];
      error.value = e instanceof Error ? e.message : 'Не удалось загрузить асаны.';
    }
  } finally {
    if (request === current) {
      request = undefined;
      loading.value = false;
      loadingMore.value = false;
    }
  }
}
function queueSearch() {
  request?.abort();
  request = undefined;
  loading.value = true;
  page.value = 1;
  clearTimeout(timer);
  timer = setTimeout(load, 250);
}
watch([query, source, sort], () => {
  remember();
  queueSearch();
});
watch(library, () => {
  filters.value = emptyFilters();
});
watch(filters, queueSearch, { deep: true });
watch(page, () => {
  if (timer === undefined) void load();
});
onMounted(async () => {
  if (props.embedded && window.matchMedia('(pointer: fine)').matches) {
    void nextTick(() => searchInput.value?.focus());
  }
  void load();
  try {
    let selected = new URLSearchParams(location.search).get('collection');
    if (!selected && readUiPreferences(uiPreferencesKey(pageProps.props.auth)).rememberFilters) {
      try {
        selected = JSON.parse(localStorage.getItem(key) || '{}').source;
      } catch {
        /* Ignore invalid preference. */
      }
    }
    if (selected === 'common' || selected === 'personal') {
      source.value = selected;
      selected = null;
    }
    let last = 1;
    for (let n = 1; n <= last; n++) {
      const result = await api<Page<Collection>>(`/api/collections?per_page=100&page=${n}`);
      if (!alive) return;
      collections.value.push(...result.data);
      last = result.last_page;
      if (selected && source.value === 'all' && result.data.some((item) => item.id === selected)) {
        source.value = selected;
        selected = null;
      }
    }
  } catch {
    // The list and search remain available if collections did not load.
  }
});
onBeforeUnmount(() => {
  alive = false;
  clearTimeout(timer);
  request?.abort();
});
</script>
<template>
  <aside
    :class="['asana-palette', { 'mobile-open': mobileOpen, embedded, continuous }]"
    :aria-busy="loading || loadingMore"
    aria-label="Выбор асаны"
  >
    <header v-if="!embedded" class="palette-heading">
      <div>
        <h2>Асаны</h2>
        <p>Асаны для вашей практики</p>
      </div>
      <button class="icon-btn close-palette" aria-label="Закрыть выбор асаны" @click="emit('close')">
        <X :size="20" />
      </button>
    </header>
    <div class="palette-filters">
      <label class="sr-only" :for="sourceInputId">Подборка асан</label
      ><AppSelect :id="sourceInputId" v-model="source" class="select" :disabled="disabled">
        <option value="all">Все асаны</option>
        <option v-if="context?.common_enabled" value="common">Общие асаны</option>
        <option v-if="context?.common_enabled && context.personal_workspace_id" value="personal">
          Мои асаны
        </option>
        <optgroup v-if="collections.length" label="Подборки">
          <option v-for="item in collections" :key="item.id" :value="item.id">{{ item.name }}</option>
        </optgroup>
      </AppSelect>
      <div class="palette-search">
        <Search :size="17" /><input
          ref="searchInput"
          v-model="query"
          class="input"
          placeholder="Найти асану"
          aria-label="Найти асану в панели"
          :disabled="disabled"
        /><button
          class="icon-btn"
          aria-label="Категории асан"
          :disabled="disabled"
          @click="facetControl?.begin()"
        >
          <SlidersHorizontal :size="17" /><span v-if="activeFilterCount" class="filter-count">{{
            activeFilterCount
          }}</span>
        </button>
      </div>
      <FacetFilters
        ref="facetControl"
        hide-trigger
        v-model="filters"
        :context="{ q: query, collection, sort, archive: 'active', library }"
        compact
      />
    </div>
    <p v-if="!embedded" class="palette-hint">
      {{ active ? 'Нажмите на асану, чтобы вставить её' : 'Выберите ячейку или перетащите асану' }}
    </p>
    <div v-if="error" class="palette-message error-banner">
      {{ error }}<button class="btn btn-ghost" @click="load"><RefreshCw :size="16" />Повторить</button>
    </div>
    <div v-if="loading" class="palette-grid">
      <div v-for="n in 6" :key="n" class="skeleton" style="height: 130px" />
    </div>
    <div v-else-if="!cards.length && !error" class="palette-empty">
      <Library :size="30" />
      <template v-if="archiveUrl">
        <h3>Есть совпадение в архиве</h3>
        <p v-if="context?.personal_workspace_id">
          Откройте карточку в библиотеке, чтобы сохранить личную копию. Оригинал останется в архиве.
        </p>
        <p v-else>В сохранённых практиках рисунки остались на месте.</p>
        <a :href="archiveUrl" target="_blank" rel="noopener" class="btn btn-secondary">Посмотреть в архиве</a>
      </template>
      <template v-else>
        <h3>{{ hasSearchFilter ? 'Асаны не найдены' : 'Здесь появятся ваши асаны' }}</h3>
        <p>
          {{
            hasSearchFilter
              ? 'Попробуйте другое название или выберите другую категорию.'
              : 'Загрузите готовые изображения в библиотеку и соберите первую подборку.'
          }}
        </p>
        <Link href="/library" class="btn btn-secondary">В библиотеку</Link>
      </template>
    </div>
    <div v-else-if="cards.length" class="palette-grid">
      <button
        v-for="card in cards"
        :key="card.id"
        class="palette-card"
        :disabled="disabled || !!card.archived_at"
        draggable="false"
        @dragstart.prevent
        @pointerdown="pointerDrag.start($event, card)"
        @click="selectCard($event, card)"
      >
        <span
          v-if="!embedded"
          data-palette-drag-handle
          class="palette-drag-handle"
          title="Перетащить карточку"
          aria-hidden="true"
          ><GripVertical :size="17"
        /></span>
        <img :src="card.thumbnail_url || card.image_url" alt="" loading="lazy" draggable="false" /><span>{{
          card.name
        }}</span
        ><small v-if="card.archived_at">В архиве</small>
        <small v-if="card.variant_source || (card.alternate_name && card.alternate_name !== card.name)">
          {{ asanaVariantLabel(card) || card.alternate_name }}
        </small>
        <small v-if="card.facet_values?.some((v) => v.dimension === 'difficulty')">{{
          card.facet_values.find((v) => v.dimension === 'difficulty')?.name
        }}</small>
      </button>
    </div>
    <footer class="palette-footer">
      <span role="status">{{ title }} · {{ total }}{{ loadingMore ? ' · Загружаем остальные' : '' }}</span>
      <div v-if="!continuous && lastPage > 1">
        <button
          class="icon-btn"
          :disabled="page <= 1 || loading"
          aria-label="Предыдущие асаны"
          @click="page--"
        >
          <ChevronLeft :size="17" /></button
        ><span>{{ page }} / {{ lastPage }}</span
        ><button
          class="icon-btn"
          :disabled="page >= lastPage || loading"
          aria-label="Следующие асаны"
          @click="page++"
        >
          <ChevronRight :size="17" />
        </button>
      </div>
    </footer>
  </aside>
  <Teleport to="body">
    <div v-if="dragPreview" class="palette-drag-preview" :style="previewStyle" aria-hidden="true">
      <img :src="dragPreview.card.thumbnail_url || dragPreview.card.image_url" alt="" />
      <span>{{ dragPreview.card.name }}</span>
    </div>
  </Teleport>
</template>
<style scoped>
.asana-palette {
  position: sticky;
  top: 24px;
  align-self: start;
  background: #fff;
  border: 1px solid var(--border);
  border-radius: var(--panel-radius);
  box-shadow: var(--panel-shadow);
  overflow: hidden;
  max-height: calc(100vh - 48px);
  display: flex;
  flex-direction: column;
}
.palette-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--panel-padding) var(--panel-padding) 20px;
}
.palette-heading h2 {
  font-size: 19px;
  font-weight: 550;
  letter-spacing: -0.025em;
  color: #29492f;
}
.palette-heading p {
  font-size: 12px;
  color: var(--muted);
  margin-top: 5px;
}
.palette-filters {
  padding: 0 var(--panel-padding);
}
.palette-filters .select {
  font-size: 14px;
}
.palette-search {
  position: relative;
  display: flex;
  align-items: center;
  margin-top: 10px;
}
.palette-search > svg {
  position: absolute;
  left: 11px;
  color: var(--muted);
}
.palette-search input {
  padding-left: 35px;
  font-size: 14px;
  padding-right: 37px;
}
.palette-search button {
  position: absolute;
  right: 4px;
}
.filter-count {
  position: absolute;
  right: 0;
  top: 0;
  min-width: 15px;
  height: 15px;
  border-radius: 50%;
  padding: 1px 3px;
  color: white;
  background: var(--accent-dark);
  font-size: 10px;
  line-height: 13px;
}
.palette-extra {
  display: grid;
  gap: 7px;
  margin-top: 9px;
}
.palette-hint {
  font-size: 12px;
  line-height: 1.6;
  color: var(--muted);
  padding: 16px var(--panel-padding);
  background: var(--surface-soft);
  border-bottom: 1px solid var(--line);
  margin-top: 16px;
}
.palette-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
  padding: var(--panel-padding);
  overflow-y: auto;
  min-height: 120px;
}
.palette-card {
  position: relative;
  user-select: none;
  border: 1px solid var(--line);
  background: #fff;
  border-radius: var(--field-radius);
  padding: 12px 8px;
  text-align: center;
  min-width: 0;
  cursor: grab;
}
.palette-card > img,
.palette-card > span:not(.palette-drag-handle),
.palette-card > small {
  pointer-events: none;
}
.palette-drag-handle {
  position: absolute;
  top: 2px;
  right: 2px;
  display: grid !important;
  place-items: center;
  width: 28px;
  height: 28px;
  margin: 0 !important;
  color: var(--muted);
  cursor: grab;
  touch-action: none;
}
.palette-drag-handle svg {
  pointer-events: none;
}
.palette-drag-preview {
  position: fixed;
  z-index: 150;
  width: 126px;
  padding: 10px;
  border: 1px solid var(--accent);
  border-radius: 13px;
  background: #fff;
  box-shadow: 0 10px 30px color-mix(in srgb, var(--text) 19%, transparent);
  pointer-events: none;
  transform: rotate(-3deg);
}
.palette-drag-preview img {
  display: block;
  width: 100%;
  height: 72px;
  object-fit: contain;
}
.palette-drag-preview span {
  display: block;
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.3;
  color: var(--accent-dark);
  text-align: center;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
@media (pointer: coarse) {
  .palette-drag-handle {
    width: 38px;
    height: 38px;
  }
}
.palette-card:hover {
  border-color: var(--accent);
  background: var(--accent-soft);
}
.palette-card img {
  height: 74px;
  width: 100%;
  object-fit: contain;
}
.palette-card span {
  display: block;
  font-size: 12px;
  color: var(--muted);
  margin-top: 8px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.palette-card small {
  display: block;
  font-size: 11px;
  margin-top: 4px;
}
.palette-empty {
  padding: 35px 24px 40px;
  text-align: center;
}
.palette-empty svg {
  margin: auto;
  color: var(--muted);
}
.palette-empty h3 {
  font-size: 16px;
  margin: 18px 0 9px;
  font-weight: 650;
}
.palette-empty p {
  font-size: 13px;
  line-height: 1.7;
  color: var(--muted);
  margin-bottom: 19px;
}
.palette-footer {
  padding: 16px var(--panel-padding);
  border-top: 1px solid var(--border);
  font-size: 12px;
  color: var(--muted);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}
.palette-footer > span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.palette-footer > div {
  display: flex;
  align-items: center;
  white-space: nowrap;
}
.palette-message {
  margin: 16px;
}
.close-palette {
  display: none;
}
.asana-palette.embedded {
  position: static;
  display: flex;
  border: 0;
  border-radius: 0;
  max-height: none;
  box-shadow: none;
  min-width: 0;
}
.embedded .palette-filters {
  padding: 0;
}
.embedded .palette-grid {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  padding: 3px;
  margin: 15px -3px 0;
  max-height: 43dvh;
  min-height: 150px;
}
.embedded .palette-card {
  cursor: pointer;
}
.embedded .palette-card span {
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.4;
}
.embedded .palette-footer {
  padding: 13px 0 0;
  margin-top: 14px;
}
.embedded .palette-empty {
  padding: 25px 10px;
}
.embedded .palette-message {
  margin: 16px 0 0;
}
.asana-palette.continuous {
  overflow: visible;
}
.continuous .palette-filters {
  display: grid;
  grid-template-columns: minmax(105px, 1fr) minmax(0, 2fr);
  align-items: center;
  gap: 8px;
}
.continuous .palette-search {
  min-width: 0;
  margin-top: 0;
}
.continuous .palette-grid {
  grid-template-columns: repeat(auto-fill, minmax(min(128px, 100%), 1fr));
  gap: 8px;
  margin-top: 8px;
  max-height: none;
  min-height: 0;
  overflow: visible;
}
.continuous .palette-card {
  padding: 8px 6px;
}
.continuous .palette-footer {
  margin-top: 8px;
  padding-top: 8px;
}
@media (max-width: 1000px) {
  .asana-palette {
    display: none;
  }
  .asana-palette.mobile-open {
    display: flex;
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    top: auto;
    z-index: 80;
    border-radius: var(--panel-radius) var(--panel-radius) 0 0;
    max-height: calc(
      min(100dvh, var(--visual-viewport-height, 100dvh)) -
        max(72px, var(--app-safe-top, env(safe-area-inset-top)))
    );
    overflow-y: auto;
    padding-bottom: var(--app-safe-bottom, env(safe-area-inset-bottom, 0px));
    box-shadow: 0 -10px 60px color-mix(in srgb, var(--text) 13%, transparent);
  }
  .mobile-open .palette-grid {
    flex: 1 1 auto;
    min-height: 100px;
  }
  .mobile-open .palette-footer {
    flex-shrink: 0;
  }
  .close-palette {
    display: inline-flex;
  }
  .palette-grid {
    grid-template-columns: repeat(auto-fill, minmax(95px, 1fr));
  }
  .palette-heading {
    padding: 16px 20px 12px;
  }
  .palette-hint {
    margin-top: 10px;
    padding: 10px 20px;
  }
  .palette-card img {
    height: 66px;
  }
  .palette-empty {
    padding: 22px;
  }
}
@media (max-width: 500px) {
  .embedded:not(.continuous) .palette-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
