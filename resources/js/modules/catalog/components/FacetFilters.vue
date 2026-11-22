<script setup lang="ts">
import AppSelect from '@/shared/AppSelect.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { SlidersHorizontal } from '@lucide/vue';
import type { Category } from '../types';
import Modal from '@/shared/Modal.vue';
import { api } from '@/shared/api';
import { errorText } from '../types';
import {
  dimensions,
  emptyFilters,
  setFilterParams,
  type CatalogFilters,
  type FacetDictionary,
} from '../facets';
import FacetChoices from './FacetChoices.vue';
const props = withDefaults(
  defineProps<{
    context?: Record<string, string>;
    compact?: boolean;
    hideTrigger?: boolean;
    label?: string;
    showOrdering?: boolean;
  }>(),
  {
    context: () => ({}),
    label: 'Категории',
  },
);
const model = defineModel<CatalogFilters>({ required: true });
const ordering = defineModel<{ archive: string; sort: string }>('ordering');
const open = ref(false),
  draft = ref<CatalogFilters>(emptyFilters()),
  draftOrdering = ref<{ archive: string; sort: string }>(),
  error = ref(''),
  busy = ref(false),
  total = ref(0);
const dictionary = ref<FacetDictionary>({ effect: [], anatomy: [], position: [], difficulty: [] });
const draftDictionary = ref<FacetDictionary>({ effect: [], anatomy: [], position: [], difficulty: [] });
const categories = ref<Category[]>([]),
  categoryError = ref('');
let categorySequence = 0;
async function loadCategories() {
  const version = ++categorySequence;
  categoryError.value = '';
  try {
    const { data } = await api<{ data: Category[] }>(
      `/api/categories?${new URLSearchParams({ library: props.context.library || 'all' })}`,
    );
    if (version === categorySequence) categories.value = data;
  } catch (e) {
    if (version === categorySequence) categoryError.value = errorText(e);
  }
}
watch(() => props.context.library, loadCategories, { immediate: true });
const selected = computed(() =>
  dimensions.flatMap((d) => (dictionary.value[d] || []).filter((v) => model.value[d].includes(v.id))),
);
const count = computed(
  () =>
    dimensions.reduce((sum, dimension) => sum + model.value[dimension].length, 0) +
    model.value.categories.length +
    Number(model.value.favorite) +
    Number(model.value.unclassified) +
    Number(!!model.value.has_bind) +
    Number(!!model.value.equipment),
);
let sequence = 0,
  timer: ReturnType<typeof setTimeout> | undefined;
async function load() {
  const version = ++sequence;
  busy.value = true;
  error.value = '';
  try {
    const params = setFilterParams(
      new URLSearchParams({ ...props.context, ...(open.value ? draftOrdering.value : null) }),
      open.value ? draft.value : model.value,
    );
    const result = await api<{ facets: FacetDictionary; total: number }>(`/api/asanas/facets?${params}`);
    if (version === sequence) {
      if (open.value) draftDictionary.value = result.facets;
      else dictionary.value = result.facets;
      total.value = result.total;
    }
  } catch (failure) {
    if (version === sequence) error.value = errorText(failure);
  } finally {
    if (version === sequence) busy.value = false;
  }
}
function begin() {
  draft.value = JSON.parse(JSON.stringify(model.value));
  draftOrdering.value = props.showOrdering && ordering.value ? { ...ordering.value } : undefined;
  draftDictionary.value = dictionary.value;
  open.value = true;
  void load();
}
defineExpose({ begin });
function apply() {
  model.value = JSON.parse(JSON.stringify(draft.value));
  if (draftOrdering.value) ordering.value = draftOrdering.value;
  dictionary.value = draftDictionary.value;
  open.value = false;
}
watch(
  () => [props.context, model.value, open.value ? draft.value : null, draftOrdering.value],
  () => {
    clearTimeout(timer);
    timer = setTimeout(load, 120);
  },
  { deep: true, immediate: true },
);
onBeforeUnmount(() => {
  sequence++;
  categorySequence++;
  clearTimeout(timer);
});
</script>
<template>
  <div class="catalog-facets">
    <div v-if="!hideTrigger" class="filter-toolbar">
      <button type="button" class="btn btn-secondary" @click="begin">
        <SlidersHorizontal :size="17" /> {{ label }}{{ count ? ` (${count})` : '' }}
      </button>
    </div>
    <div v-if="selected.length" class="selected-facets">
      <button
        v-for="value in selected"
        :key="value.id"
        class="btn btn-ghost"
        type="button"
        :aria-label="`Снять фильтр ${value.name}`"
        @click="
          model = { ...model, [value.dimension]: model[value.dimension].filter((id) => id !== value.id) }
        "
      >
        {{ value.name }} ×
      </button>
    </div>
    <p v-if="error" class="error-banner" role="alert">
      {{ error }} <button class="btn btn-ghost" type="button" @click="load">Повторить</button>
    </p>
    <Modal :open="open" :title="showOrdering ? 'Фильтры асан' : 'Категории асан'" @close="open = false">
      <div v-if="draftOrdering" class="ordering-filters">
        <label class="field">
          <span class="label">Карточки</span>
          <AppSelect v-model="draftOrdering.archive" class="select">
            <option value="active">Активные</option>
            <option value="archived">В архиве</option>
          </AppSelect>
        </label>
        <label class="field">
          <span class="label">Сортировка</span>
          <AppSelect v-model="draftOrdering.sort" class="select">
            <option value="name_asc">По алфавиту: А–Я</option>
            <option value="name_desc">По алфавиту: Я–А</option>
            <option value="recent">Недавно добавленные</option>
            <option value="used_recently">Недавно использованные</option>
          </AppSelect>
        </label>
      </div>
      <p v-if="categoryError" class="error-banner" role="alert">
        {{ categoryError }}
        <button class="btn btn-ghost" @click="loadCategories">Повторить загрузку личных категорий</button>
      </p>
      <fieldset v-if="categories.length" class="personal-categories">
        <legend>Мои категории</legend>
        <label v-for="category in categories" :key="category.id" class="category-chip">
          <input v-model="draft.categories" type="checkbox" :value="category.id" />{{ category.name }}
        </label>
      </fieldset>
      <div class="filter-toolbar modal-quick-filters">
        <label><input v-model="draft.favorite" type="checkbox" /> Избранное</label>
        <label><input v-model="draft.unclassified" type="checkbox" /> Не размечены</label>
      </div>
      <FacetChoices v-model="draft" :dictionary="draftDictionary" />
      <div class="advanced-filters">
        <label
          >Замок / связанное положение рук<AppSelect v-model="draft.has_bind" class="select">
            <option value="">Любое</option>
            <option value="yes">С замком</option>
            <option value="no">Без замка</option>
            <option value="unknown">Не указано</option>
          </AppSelect></label
        ><label
          >Оборудование<input v-model="draft.equipment" class="input" placeholder="Например: блок"
        /></label>
      </div>
      <p v-if="error" class="error-banner" role="alert">{{ error }}</p>
      <template #footer
        ><button type="button" class="btn btn-ghost" @click="draft = emptyFilters()">Сбросить</button
        ><button type="button" class="btn btn-secondary" @click="open = false">Отмена</button
        ><button type="button" class="btn btn-primary" @click="apply">
          {{ busy || error ? 'Применить' : `Показать результаты (${total})` }}
        </button></template
      >
    </Modal>
  </div>
</template>
<style scoped>
.catalog-facets {
  margin: 14px 0;
}
.filter-toolbar,
.selected-facets {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.filter-toolbar label {
  font-size: 0.83rem;
  display: flex;
  align-items: center;
  gap: 5px;
}
.selected-facets {
  margin-top: 8px;
}
.selected-facets .btn {
  font-size: 13px;
  min-height: 44px;
}
.desktop-facets {
  margin-top: 12px;
}
.desktop-facets :deep(.facet-choices) {
  grid-template-columns: repeat(4, minmax(0, 1fr));
  align-items: start;
}
.personal-categories {
  border: 0;
  padding: 0;
  margin-bottom: 20px;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.personal-categories legend {
  margin-bottom: 10px;
  font-weight: 600;
}
.category-chip {
  min-height: var(--control-height);
  display: inline-flex;
  gap: 7px;
  align-items: center;
  border: 1px solid var(--line);
  border-radius: 999px;
  padding: 10px 14px;
  background: var(--glass);
}
.category-chip:has(input:checked) {
  background: var(--accent-soft);
  border-color: var(--accent);
}
.modal-quick-filters {
  margin-bottom: 20px;
}
.advanced-filters {
  display: grid;
  gap: 14px;
  margin-top: 20px;
}
.ordering-filters {
  display: grid;
  gap: 10px;
  margin-bottom: 18px;
}
.advanced-filters label {
  display: grid;
  gap: 6px;
  font-size: 0.85rem;
}
@media (max-width: 800px) {
  .desktop-facets {
    display: none;
  }
}
@supports (padding: env(safe-area-inset-bottom)) {
  :deep(.modal-footer) {
    padding-bottom: max(16px, env(safe-area-inset-bottom));
  }
}
</style>
