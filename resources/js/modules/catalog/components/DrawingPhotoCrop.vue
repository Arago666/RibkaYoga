<script setup lang="ts">
import { computed, ref } from 'vue';
import { DialogContent, DialogOverlay, DialogPortal, DialogRoot, DialogTitle } from 'reka-ui';
import { X } from '@lucide/vue';
import type { DrawingElement, Point } from '../drawing';
import { boundsCenter, confineElement, elementBounds, rotatePoint } from '../drawingGeometry';

const props = defineProps<{ photo: DrawingElement; busy: boolean; saveError: string }>();
const emit = defineEmits<{ close: []; apply: [photo: DrawingElement] }>();

const stage = ref<HTMLDivElement | null>(null);
const image = ref<HTMLImageElement | null>(null);
const size = ref({ width: 0, height: 0 });
const trim = ref({ left: 0, top: 0, right: 0, bottom: 0 });
const error = ref('');
const edges = [
  { id: 'left', label: 'Слева', opposite: 'right', size: 'width' },
  { id: 'right', label: 'Справа', opposite: 'left', size: 'width' },
  { id: 'top', label: 'Сверху', opposite: 'bottom', size: 'height' },
  { id: 'bottom', label: 'Снизу', opposite: 'top', size: 'height' },
] as const;
const corners = [
  { x: 'left', y: 'top' },
  { x: 'right', y: 'top' },
  { x: 'left', y: 'bottom' },
  { x: 'right', y: 'bottom' },
] as const;
type Edge = (typeof edges)[number]['id'];
type Corner = (typeof corners)[number];
let drag: { corner: Corner; pointer: number; start: Point; from: typeof trim.value } | null = null;

const loaded = computed(() => size.value.width > 0 && size.value.height > 0);
const hasTrim = computed(() => Object.values(trim.value).some((value) => value > 0));
// A vertical reflection in the canvas is stored as a horizontal reflection and a half-turn.
const halfTurn = computed(() => Math.abs(props.photo.rotation % 360) === 180);
const previewFlipX = computed(() => Boolean(props.photo.flip_x) !== halfTurn.value);
const trimStyle = computed(() => ({
  left: `${(100 * trim.value.left) / size.value.width}%`,
  right: `${(100 * trim.value.right) / size.value.width}%`,
  top: `${(100 * trim.value.top) / size.value.height}%`,
  bottom: `${(100 * trim.value.bottom) / size.value.height}%`,
}));

function readSize(event: Event) {
  const photo = event.currentTarget as HTMLImageElement;
  size.value = { width: photo.naturalWidth, height: photo.naturalHeight };
}

function limit(edge: Edge) {
  const rule = edges.find((item) => item.id === edge)!;
  return Math.max(0, size.value[rule.size] - trim.value[rule.opposite] - 1);
}

function setTrim(edge: Edge, value: number) {
  trim.value[edge] = Math.max(0, Math.min(limit(edge), Math.round(value || 0)));
}

function changeEdge(edge: Edge, event: Event) {
  const input = event.currentTarget as HTMLInputElement;
  setTrim(edge, input.valueAsNumber);
  input.value = String(trim.value[edge]);
}

function beginDrag(corner: Corner, event: PointerEvent) {
  if (props.busy || event.button !== 0 || drag) return;
  drag = {
    corner,
    pointer: event.pointerId,
    start: { x: event.clientX, y: event.clientY },
    from: { ...trim.value },
  };
  (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

function moveDrag(event: PointerEvent) {
  if (drag?.pointer !== event.pointerId || !stage.value) return;
  const rect = stage.value.getBoundingClientRect();
  const { corner, start, from } = drag;
  const dx = ((event.clientX - start.x) / rect.width) * size.value.width;
  const dy = ((event.clientY - start.y) / rect.height) * size.value.height;
  setTrim(corner.x, from[corner.x] + (corner.x === 'left' ? dx : -dx));
  setTrim(corner.y, from[corner.y] + (corner.y === 'top' ? dy : -dy));
}

function endDrag(event: PointerEvent) {
  if (drag?.pointer === event.pointerId) drag = null;
}

function applyCrop() {
  if (!image.value || !loaded.value || !hasTrim.value || props.busy) return;
  error.value = '';
  try {
    const { photo } = props;
    const { left, top, right, bottom } = trim.value;
    const pixels = size.value;
    const width = pixels.width - left - right;
    const height = pixels.height - top - bottom;
    const buffer = document.createElement('canvas');
    buffer.width = width;
    buffer.height = height;
    const ctx = buffer.getContext('2d');
    if (!ctx) throw new Error('Браузер не поддерживает кадрирование.');
    const sourceLeft = previewFlipX.value ? right : left;
    const sourceTop = halfTurn.value ? bottom : top;
    ctx.drawImage(image.value, sourceLeft, sourceTop, width, height, 0, 0, width, height);
    const mime = photo.image_data?.slice(5, photo.image_data.indexOf(';')) ?? 'image/png';
    const bounds = elementBounds(photo);
    const newWidth = Math.max(1, (width / pixels.width) * bounds.width);
    const newHeight = Math.max(1, (height / pixels.height) * bounds.height);
    const localCenter = {
      x: bounds.x + (((halfTurn.value ? right : left) + width / 2) / pixels.width) * bounds.width,
      y: bounds.y + ((sourceTop + height / 2) / pixels.height) * bounds.height,
    };
    const center = rotatePoint(localCenter, boundsCenter(bounds), photo.rotation);
    emit(
      'apply',
      confineElement({
        ...photo,
        points: [
          { x: center.x - newWidth / 2, y: center.y - newHeight / 2 },
          { x: center.x + newWidth / 2, y: center.y + newHeight / 2 },
        ],
        image_data: buffer.toDataURL(mime, 0.92),
      }),
    );
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Не удалось кадрировать фото.';
  }
}
</script>

<template>
  <DialogRoot :open="true" @update:open="(open) => !open && !busy && emit('close')">
    <DialogPortal>
      <DialogOverlay class="modal-overlay photo-crop-overlay" />
      <DialogContent
        class="modal-content photo-crop-modal"
        :aria-describedby="undefined"
        @pointer-down-outside.prevent
        @escape-key-down="(event) => busy && event.preventDefault()"
      >
        <header class="modal-header">
          <DialogTitle class="modal-title">Кадрировать фото</DialogTitle>
          <button type="button" class="icon-btn" aria-label="Закрыть" :disabled="busy" @click="emit('close')">
            <X :size="20" />
          </button>
        </header>
        <div class="modal-body crop-body">
          <div
            v-show="loaded"
            ref="stage"
            class="crop-stage"
            :style="{ width: `min(100%, ${(42 * size.width) / Math.max(1, size.height)}dvh)` }"
          >
            <img
              ref="image"
              :src="photo.image_data"
              :style="{ transform: `scale(${previewFlipX ? -1 : 1}, ${halfTurn ? -1 : 1})` }"
              alt="Область кадрирования фотографии"
              draggable="false"
              @load="readSize"
              @error="error = 'Не удалось открыть фото.'"
            />
            <div v-if="loaded" class="crop-frame" :style="trimStyle" aria-hidden="true">
              <span
                v-for="corner in corners"
                :key="corner.x + corner.y"
                class="crop-corner"
                :class="[corner.x, corner.y]"
                @pointerdown.prevent="beginDrag(corner, $event)"
                @pointermove="moveDrag"
                @pointerup="endDrag"
                @pointercancel="endDrag"
                @lostpointercapture="endDrag"
              />
            </div>
          </div>
          <fieldset v-if="loaded" class="crop-fields" :disabled="busy">
            <legend>Обрезать края в пикселях</legend>
            <label v-for="edge in edges" :key="edge.id">
              {{ edge.label }}
              <input
                class="input"
                type="number"
                inputmode="numeric"
                min="0"
                :max="limit(edge.id)"
                :value="trim[edge.id]"
                @input="setTrim(edge.id, ($event.currentTarget as HTMLInputElement).valueAsNumber)"
                @change="changeEdge(edge.id, $event)"
              />
            </label>
          </fieldset>
          <p v-if="error || saveError" class="error-banner" role="alert">{{ error || saveError }}</p>
        </div>
        <footer class="modal-footer">
          <button type="button" class="btn btn-secondary" :disabled="busy" @click="emit('close')">
            Отмена
          </button>
          <button type="button" class="btn btn-primary" :disabled="busy || !hasTrim" @click="applyCrop">
            {{ busy ? 'Применяем…' : 'Применить' }}
          </button>
        </footer>
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>

<style scoped>
.photo-crop-overlay {
  z-index: 170;
}
.photo-crop-modal {
  z-index: 171;
}
.crop-body {
  display: grid;
  gap: 16px;
}
.crop-stage {
  position: relative;
  justify-self: center;
  overflow: hidden;
  background: var(--soft);
}
.crop-stage img {
  display: block;
  width: 100%;
  height: auto;
  user-select: none;
}
.crop-frame {
  position: absolute;
  box-shadow:
    0 0 0 100vmax rgb(0 0 0 / 48%),
    inset 0 0 0 2px #fff;
  pointer-events: none;
}
.crop-corner {
  position: absolute;
  width: 36px;
  height: 36px;
  pointer-events: auto;
  touch-action: none;
}
.crop-corner::after {
  position: absolute;
  inset: 11px;
  content: '';
  border: 2px solid #fff;
  border-radius: 50%;
  background: var(--accent-dark);
}
.crop-corner.top {
  top: -9px;
}
.crop-corner.bottom {
  bottom: -9px;
}
.crop-corner.left {
  left: -9px;
}
.crop-corner.right {
  right: -9px;
}
.crop-corner.top.left,
.crop-corner.bottom.right {
  cursor: nwse-resize;
}
.crop-corner.top.right,
.crop-corner.bottom.left {
  cursor: nesw-resize;
}
.crop-fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(108px, 1fr));
  gap: 8px;
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}
.crop-fields legend {
  margin-bottom: 10px;
  padding: 0;
  font-weight: 600;
}
.crop-fields label {
  display: grid;
  gap: 4px;
}
.crop-fields input {
  width: 100%;
}
</style>
