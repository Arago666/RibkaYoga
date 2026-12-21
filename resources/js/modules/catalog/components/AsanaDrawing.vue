<script setup lang="ts">
import AppSelect from '@/shared/AppSelect.vue';
import DrawingPhotoCrop from './DrawingPhotoCrop.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRaw, watch } from 'vue';
import { DialogRoot, DialogOverlay, DialogContent, DialogTitle } from 'reka-ui';
import {
  Pencil,
  Eraser,
  Undo2,
  Redo2,
  Trash2,
  Download,
  Upload,
  Check,
  MousePointer2,
  Hand,
  Move,
  Minus,
  Plus,
  Circle,
  Spline,
  PersonStanding,
  Copy,
  RotateCw,
  Maximize2,
  FlipHorizontal2,
  FlipVertical2,
  Highlighter,
  Crop,
  ImagePlus,
  Layers,
  SlidersHorizontal,
  X,
} from '@lucide/vue';
import {
  selectionBounds,
  frameCorners,
  moveElements,
  rotateElements,
  scaleElements,
  fitElements,
  selectedByPolygon,
  normalizeSelection,
} from '../drawingSelection';
import { uid } from '@/shared/uuid';
import { downloadJson, imageFileName, type ImageTaskContext } from '../imageTools';
import { exportDrawingDocument, paintDrawingDocument } from '../drawingCanvas';
import {
  cloneDrawing,
  drawingLimits,
  drawingPointCount,
  emptyDrawing,
  parseDrawing,
  type DrawingDocument,
  type DrawingElement,
  type DrawingKind,
  type Point,
} from '../drawing';
import {
  boundsCenter,
  curveMidpoint,
  confineElement,
  drawingHeadCenter,
  drawingImagesReady,
  drawElement,
  prepareDrawingImages,
  editPoints,
  elementBounds,
  hitElement,
  jointNames,
  lineToCurve,
  mirrorElement,
  moveElement,
  movePenAnchor,
  penAnchorIndices,
  rotatePoint,
  rotationHandle,
  quadraticControlPoint,
  selectionCorners,
  snapLineEndpoint,
  worldPoint,
  type DrawingGuide,
} from '../drawingGeometry';

const props = withDefaults(
  defineProps<{
    context: ImageTaskContext;
    disabled?: boolean;
    initialDrawing?: DrawingDocument | null;
    draftKey?: string;
    active?: boolean;
    sketchbook?: boolean;
  }>(),
  { disabled: false, initialDrawing: null, draftKey: '', active: true, sketchbook: false },
);
const propertiesOpen = ref(
  (props.sketchbook || !props.initialDrawing) && !window.matchMedia('(max-width: 760px)').matches,
);
const emit = defineEmits<{
  image: [file: File, drawing: DrawingDocument];
  change: [drawing: DrawingDocument];
  dirty: [dirty: boolean];
  close: [];
}>();

type Tool =
  Exclude<DrawingKind, 'image'> | 'asana' | 'select' | 'lasso' | 'rotate' | 'hand' | 'pan' | 'marker';
interface Snapshot {
  drawing: DrawingDocument;
  brushWidth: number;
  brushColor?: string;
  brushOpacity?: number;
}
interface Interaction {
  mode:
    | 'draw'
    | 'move'
    | 'resize'
    | 'head-resize'
    | 'rotate'
    | 'point'
    | 'pan'
    | 'box'
    | 'lasso'
    | 'group-move'
    | 'group-rotate'
    | 'group-resize';
  pointer: number;
  start: Point;
  before: string;
  original?: DrawingElement;
  originals?: DrawingElement[];
  selectionBefore?: string[];
  additive?: boolean;
  element?: DrawingElement;
  index?: number;
  pan?: Point;
  head?: boolean;
  headDragged?: boolean;
  mirrorAxis?: number;
  mirrorId?: string;
  previousSegment?: [Point, Point];
}
const root = ref<HTMLElement | null>(null);
const viewport = ref<HTMLDivElement | null>(null);
const canvas = ref<HTMLCanvasElement | null>(null);
const canvasWidth = ref(1024);
const importInput = ref<HTMLInputElement | null>(null);
const photoInput = ref<HTMLInputElement | null>(null);
const fixedSheet = ref(props.sketchbook);
const drawing = ref<DrawingDocument>(emptyDrawing());
const tool = ref<Tool>('asana');
const symmetry = ref(false),
  snapping = ref(true);
const headCenter = computed(() => drawingHeadCenter(drawing.value.elements));
const guides = ref<DrawingGuide[]>([]),
  snapLabel = ref<string | null>(null);
const branch = ref<{ start: Point; segment?: [Point, Point] } | null>(null);
const showSelection = computed(() => ['asana', 'select', 'lasso', 'rotate', 'hand'].includes(tool.value));
const brushWidth = ref(5),
  brushColor = ref('#111111'),
  brushOpacity = ref(1);
const markerColors = [
  { color: '#ffe35b', label: 'Жёлтый' },
  { color: '#ff92b6', label: 'Розовый' },
  { color: '#89d66b', label: 'Зелёный' },
  { color: '#77c7fd', label: 'Голубой' },
  { color: '#bd98ff', label: 'Сиреневый' },
];
const markerColor = ref(markerColors[0].color);
const markerWidth = ref(48);
const markerTransparency = ref(60);
const croppingPhoto = ref<DrawingElement | null>(null);
const cropButton = ref<HTMLButtonElement | null>(null);
const cropError = ref('');
const selectedIds = ref<string[]>([]),
  selectionPath = ref<Point[]>([]),
  additiveSelection = ref(false);
const selectedElements = computed(() =>
  drawing.value.elements.filter((element) => selectedIds.value.includes(element.id)),
);
function setSelection(ids: string[], expand = true) {
  const selected = new Set(ids);
  if (expand) {
    const groups = new Set(
      drawing.value.elements.filter((e) => selected.has(e.id) && e.group_id).map((e) => e.group_id),
    );
    for (const element of drawing.value.elements)
      if (element.group_id && groups.has(element.group_id)) selected.add(element.id);
  }
  selectedIds.value = drawing.value.elements.filter((e) => selected.has(e.id)).map((e) => e.id);
  selectedId.value = selectedIds.value[0] ?? null;
}
function toggleSelection(element: DrawingElement, additive = false) {
  const ids = element.group_id
    ? drawing.value.elements.filter((e) => e.group_id === element.group_id).map((e) => e.id)
    : [element.id];
  setSelection(
    additive
      ? selectedIds.value.includes(element.id)
        ? selectedIds.value.filter((id) => !ids.includes(id))
        : [...selectedIds.value, ...ids]
      : ids,
  );
}
const selectedId = ref<string | null>(null);
watch(selectedId, (id) => {
  if (id && !selectedIds.value.includes(id)) setSelection([id]);
  else if (!id) selectedIds.value = [];
});
const selected = computed(() => (selectedElements.value.length === 1 ? selectedElements.value[0] : null));
const selectedPhoto = computed(() => (selected.value?.kind === 'image' ? selected.value : null));
const multiple = computed(() => selectedElements.value.length > 1);
const groupBounds = computed(() => selectionBounds(selectedElements.value));
const current = ref<DrawingElement | null>(null);
const interacting = ref(false);
const undoStack = ref<string[]>([]),
  redoStack = ref<string[]>([]);
const error = ref(''),
  draftError = ref(''),
  busy = ref(false),
  dirty = ref(false);
const restoreCandidate = ref<DrawingDocument | null>(null);
const zoom = ref(1),
  pan = ref<Point>({ x: 0, y: 0 }),
  fullscreen = ref(false);
const pointIndex = ref(0),
  spacePan = ref(false);
const locked = computed(() => props.disabled || busy.value);
const tools = [
  { id: 'asana', label: 'Асана', hint: 'Сначала голова, затем линии (A)', icon: PersonStanding },
  { id: 'select', label: 'Выделение', hint: 'Выделить и изменить элемент (V)', icon: MousePointer2 },
  { id: 'lasso', label: 'Лассо', hint: 'Обвести несколько элементов', icon: MousePointer2 },
  { id: 'rotate', label: 'Вращение', hint: 'Вращать выбранный элемент (R)', icon: RotateCw },
  { id: 'pen', label: 'Перо', hint: 'Рисовать от руки (P)', icon: Pencil },
  { id: 'marker', label: 'Маркер', hint: 'Выделить полупрозрачным цветом', icon: Highlighter },
  { id: 'eraser', label: 'Ластик', hint: 'Стереть часть рисунка (E)', icon: Eraser },
  { id: 'line', label: 'Линия', hint: 'Провести прямую линию (L)', icon: Minus },
  { id: 'curve', label: 'Кривая', hint: 'Нарисовать изгиб и изменить его точки (C)', icon: Spline },
  { id: 'ellipse', label: 'Круг', hint: 'Нарисовать круг или эллипс (O)', icon: Circle },
  { id: 'hand', label: 'Рука', hint: 'Переместить фигуру внутри листа (H)', icon: Hand },
] as const;
const kindNames: Record<DrawingKind, string> = {
  pen: 'Линия от руки',
  eraser: 'След ластика',
  line: 'Прямая линия',
  curve: 'Кривая',
  ellipse: 'Круг / эллипс',
  figure: 'Человечек',
  image: 'Фото',
};
const editablePoints = computed(() => {
  const element = selected.value;
  if (!element) return [];
  const indices =
    element.kind === 'pen'
      ? penAnchorIndices(element.points)
      : ['line', 'curve', 'figure'].includes(element.kind)
        ? element.points.map((_, index) => index)
        : [];
  return indices.map((index) => ({
    ...(element.kind === 'curve' && index === 1
      ? curveMidpoint(element)
      : worldPoint(element.points[index], element)),
    index,
  }));
});
const corners = computed(() =>
  multiple.value ? frameCorners(groupBounds.value) : selected.value ? selectionCorners(selected.value) : [],
);
const rotateHandle = computed(() =>
  multiple.value
    ? { x: groupBounds.value.x + groupBounds.value.width / 2, y: groupBounds.value.y - 35 }
    : selected.value
      ? rotationHandle(selected.value)
      : null,
);
const selectedBounds = computed(() => (selected.value ? elementBounds(selected.value) : null));
const polygon = computed(() => corners.value.map((point) => `${point.x},${point.y}`).join(' '));
const paper = computed(() => drawing.value.paper ?? { style: 'blank' as const, opacity: 0.3, print: false });
const opacityValue = computed(() =>
  Math.round(
    (selectedElements.value.length ? (selectedElements.value[0].opacity ?? 1) : brushOpacity.value) * 100,
  ),
);
const surfaceStyle = computed(() => ({
  transform: `translate(${pan.value.x}px, ${pan.value.y}px) scale(${zoom.value})`,
}));
const pointNames = computed(() =>
  selected.value?.kind === 'figure'
    ? jointNames
    : selected.value?.kind === 'curve'
      ? ['Начало', 'Изгиб', 'Конец']
      : ['Начало', 'Конец'],
);
let interaction: Interaction | null = null;
let frame = 0;
let strokeBackground: HTMLCanvasElement | undefined;
let strokeBackgroundSource: DrawingDocument | undefined;
let preparingPhotos: DrawingElement[] | undefined;
let canvasObserver: ResizeObserver | null = null;
let draftTimer: ReturnType<typeof setTimeout> | null = null;
let currentDraftKey = '';
let appliedFingerprint = JSON.stringify(emptyDrawing());
let lastSnapshot = '';
let initialized = false;
let initialVersion = 0;
let pendingCardSave = false;
let lastWrittenDraft: string | null = null;
let offeredDraft: string | null = null;
let numericResize: { id: string; axis: 'width' | 'height'; original: DrawingElement; before: string } | null =
  null;

function snapshot(): string {
  return JSON.stringify({
    drawing: drawing.value,
    brushWidth: brushWidth.value,
    brushColor: brushColor.value,
    brushOpacity: brushOpacity.value,
  } satisfies Snapshot);
}
function fingerprint(): string {
  return JSON.stringify(drawing.value);
}
function updateDirty() {
  dirty.value = fingerprint() !== appliedFingerprint;
  emit('dirty', dirty.value);
}
function trimHistory(stack: string[]) {
  let size = stack.reduce((total, item) => total + item.length, 0);
  while (stack.length > 30 || (size > 12 * 1024 * 1024 && stack.length > 1)) size -= stack.shift()!.length;
}
function changed() {
  restoreCandidate.value = null;
  strokeBackgroundSource = undefined;
  if (!props.sketchbook) updateDirty();
  emit('change', cloneDrawing(drawing.value));
  saveDraftSoon();
  scheduleRender();
}
function commit(before = lastSnapshot) {
  const after = snapshot();
  if (before && before !== after) {
    undoStack.value.push(before);
    trimHistory(undoStack.value);
    redoStack.value = [];
    changed();
  }
  lastSnapshot = after;
  numericResize = null;
  scheduleRender();
}
function restoreSnapshot(value: string) {
  // History is written locally by snapshot(). Restore its working state exactly.
  const state = JSON.parse(value) as Snapshot;
  drawing.value = state.drawing;
  brushWidth.value = state.brushWidth;
  brushColor.value = state.brushColor ?? '#111111';
  brushOpacity.value = state.brushOpacity ?? 1;
  setSelection(selectedIds.value);
  pointIndex.value = 0;
  branch.value = null;
  guides.value = [];
  snapLabel.value = null;
  lastSnapshot = snapshot();
  changed();
}
function undo() {
  if (locked.value || interacting.value) return;
  const previous = undoStack.value.pop();
  if (!previous) return;
  redoStack.value.push(snapshot());
  restoreSnapshot(previous);
}
function redo() {
  if (locked.value || interacting.value) return;
  const next = redoStack.value.pop();
  if (!next) return;
  undoStack.value.push(snapshot());
  restoreSnapshot(next);
}
function draftStorageKey(): string {
  return `ribka-drawing-draft:${currentDraftKey}`;
}
function saveDraftSoon() {
  if (draftTimer) clearTimeout(draftTimer);
  draftTimer = setTimeout(saveDraft, 350);
}
function saveDraft() {
  if (draftTimer) clearTimeout(draftTimer);
  draftTimer = null;
  if (!currentDraftKey || !initialized) return;
  try {
    const source = fingerprint();
    // Opening or closing an unchanged card must not replace a recoverable draft.
    if (source === appliedFingerprint && !pendingCardSave) {
      if (lastWrittenDraft && localStorage.getItem(draftStorageKey()) === lastWrittenDraft)
        localStorage.removeItem(draftStorageKey());
      lastWrittenDraft = null;
      return;
    }
    if (new TextEncoder().encode(source).length > drawingLimits.bytes)
      throw new Error('Исходник рисунка больше 4 МБ. Удалите лишние элементы и скачайте исходник.');
    localStorage.setItem(draftStorageKey(), source);
    lastWrittenDraft = source;
    draftError.value = '';
  } catch (failure) {
    draftError.value =
      failure instanceof Error && failure.message.includes('4 МБ')
        ? failure.message
        : 'Браузер не смог сохранить черновик. Скачайте исходник, чтобы не потерять рисунок.';
  }
}
function offerDraft() {
  restoreCandidate.value = null;
  offeredDraft = null;
  if (!currentDraftKey) return;
  try {
    const source = localStorage.getItem(draftStorageKey());
    if (!source || source === appliedFingerprint) return;
    restoreCandidate.value = parseDrawing(JSON.parse(source));
    offeredDraft = source;
  } catch {
    draftError.value =
      'Сохранённый черновик не удалось открыть. Можно продолжить работу и сохранить новый исходник.';
  }
}
function restoreDraft() {
  if (!restoreCandidate.value || locked.value || interacting.value) return;
  const before = snapshot();
  drawing.value = cloneDrawing(restoreCandidate.value);
  restoreCandidate.value = null;
  selectedId.value = null;
  commit(before);
}
function ignoreDraft() {
  if (locked.value) return;
  restoreCandidate.value = null;
  try {
    if (currentDraftKey && localStorage.getItem(draftStorageKey()) === offeredDraft)
      localStorage.removeItem(draftStorageKey());
  } catch {
    /* Storage can be unavailable. */
  }
  draftError.value = '';
  offeredDraft = null;
}
function discardDraft() {
  if (draftTimer) clearTimeout(draftTimer);
  draftTimer = null;
  try {
    if (currentDraftKey) {
      const stored = localStorage.getItem(draftStorageKey());
      if (stored === lastWrittenDraft || stored === fingerprint()) localStorage.removeItem(draftStorageKey());
    }
  } catch {
    /* The saved card remains authoritative. */
  }
  restoreCandidate.value = null;
  draftError.value = '';
  appliedFingerprint = fingerprint();
  pendingCardSave = false;
  lastWrittenDraft = null;
  offeredDraft = null;
  updateDirty();
}
function hasUnappliedChanges(): boolean {
  return (
    fingerprint() !== appliedFingerprint ||
    Boolean(current.value) ||
    Boolean(interaction && interaction.mode !== 'pan' && snapshot() !== interaction.before)
  );
}
watch(
  [() => props.initialDrawing, () => props.draftKey],
  async ([source, key]) => {
    const version = ++initialVersion;
    let initial: DrawingDocument;
    try {
      initial = source ? parseDrawing(source) : emptyDrawing();
    } catch (failure) {
      error.value = failure instanceof Error ? failure.message : 'Не удалось открыть рисунок.';
      return;
    }
    const nextFingerprint = JSON.stringify(initial);
    if (initialized && key === currentDraftKey && nextFingerprint === fingerprint()) {
      appliedFingerprint = nextFingerprint;
      updateDirty();
      return;
    }
    if (initialized && draftTimer) saveDraft();
    currentDraftKey = key;
    pendingCardSave = false;
    lastWrittenDraft = null;
    offeredDraft = null;
    drawing.value = initial;
    appliedFingerprint = nextFingerprint;
    setSelection([]);
    current.value = null;
    numericResize = null;
    interaction = null;
    branch.value = null;
    guides.value = [];
    snapLabel.value = null;
    interacting.value = false;
    undoStack.value = [];
    redoStack.value = [];
    lastSnapshot = snapshot();
    initialized = true;
    updateDirty();
    offerDraft();
    await nextTick();
    if (version === initialVersion) render();
  },
  { immediate: true },
);
watch(
  () => props.active,
  (value) => {
    if (!value) {
      croppingPhoto.value = null;
      spacePan.value = false;
      fullscreen.value = false;
      if (interaction) finish();
    }
  },
);
watch(fullscreen, async () => {
  await nextTick();
  render();
  if (props.active) canvas.value?.focus({ preventScroll: true });
});
watch(
  canvas,
  (element) => {
    canvasObserver?.disconnect();
    canvasObserver = null;
    if (!element) return;
    canvasWidth.value = element.getBoundingClientRect().width / zoom.value;
    canvasObserver = new ResizeObserver(([entry]) => {
      if (entry) canvasWidth.value = entry.contentRect.width;
    });
    canvasObserver.observe(element);
  },
  { flush: 'post' },
);

function renderTo(target: HTMLCanvasElement) {
  const source = toRaw(drawing.value);
  const ctx = target.getContext('2d')!;
  if (interaction?.mode === 'draw') {
    if (!strokeBackground) {
      strokeBackground = document.createElement('canvas');
      strokeBackground.width = source.width;
      strokeBackground.height = source.height;
    }
    if (strokeBackgroundSource !== source) {
      paintDrawingDocument(strokeBackground, source, true);
      strokeBackgroundSource = source;
    }
    ctx.drawImage(strokeBackground, 0, 0);
  } else {
    strokeBackgroundSource = undefined;
    paintDrawingDocument(target, source, true);
  }
  if (current.value) drawElement(ctx, toRaw(current.value), source.smoothing);
  const mirrored = mirroredCurrent();
  if (mirrored) drawElement(ctx, mirrored, source.smoothing);
}
function render() {
  if (canvas.value) renderTo(canvas.value);
  const elements = toRaw(drawing.value.elements);
  if (preparingPhotos === elements || drawingImagesReady(elements)) return;
  preparingPhotos = elements;
  void prepareDrawingImages(elements)
    .then(() => {
      if (preparingPhotos === elements) preparingPhotos = undefined;
      if (elements !== toRaw(drawing.value.elements)) return;
      strokeBackgroundSource = undefined;
      if (canvas.value) scheduleRender();
    })
    .catch(() => {
      if (elements === toRaw(drawing.value.elements))
        error.value = 'Не удалось прочитать фотографию в рисунке.';
    });
}
function setOpacity(value: number) {
  brushOpacity.value = value / 100;
  if (selectedElements.value.length) {
    drawing.value.version = 2;
    replaceMany(selectedElements.value.map((element) => ({ ...element, opacity: brushOpacity.value })));
  }
}
function updatePaper(values: Partial<NonNullable<DrawingDocument['paper']>>) {
  if (locked.value || interacting.value) return;
  drawing.value.version = 2;
  drawing.value.paper = { ...paper.value, ...values };
  commit();
}
function orderSelection(front: boolean) {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  const chosen = new Set(selectedIds.value);
  const picked = drawing.value.elements.filter((element) => chosen.has(element.id));
  const others = drawing.value.elements.filter((element) => !chosen.has(element.id));
  drawing.value.elements = front ? [...others, ...picked] : [...picked, ...others];
  commit();
}
async function addPhoto(event: Event) {
  const input = event.target as HTMLInputElement,
    file = input.files?.[0];
  input.value = '';
  if (!file || locked.value || interacting.value) return;
  error.value = '';
  busy.value = true;
  const version = initialVersion;
  const url = URL.createObjectURL(file);
  try {
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > 10 * 1024 * 1024)
      throw new Error('Выберите PNG, JPEG или WebP до 10 МБ.');
    const photo = new Image();
    photo.src = url;
    await photo.decode();
    if (photo.naturalWidth * photo.naturalHeight > 40_000_000)
      throw new Error('Фотография слишком большая. Выберите изображение до 40 мегапикселей.');
    const ratio = Math.min(1, 1024 / Math.max(photo.naturalWidth, photo.naturalHeight));
    const buffer = document.createElement('canvas');
    buffer.width = Math.max(1, Math.round(photo.naturalWidth * ratio));
    buffer.height = Math.max(1, Math.round(photo.naturalHeight * ratio));
    const ctx = buffer.getContext('2d');
    if (!ctx) throw new Error('Браузер не поддерживает изображения.');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, buffer.width, buffer.height);
    ctx.drawImage(photo, 0, 0, buffer.width, buffer.height);
    const image_data = buffer.toDataURL('image/jpeg', 0.86);
    const scale = 768 / Math.max(buffer.width, buffer.height);
    const width = buffer.width * scale,
      height = buffer.height * scale;
    const element: DrawingElement = {
      id: uid(),
      kind: 'image',
      width: 1,
      rotation: 0,
      opacity: brushOpacity.value,
      image_data,
      points: [
        { x: (1024 - width) / 2, y: (1024 - height) / 2 },
        { x: (1024 + width) / 2, y: (1024 + height) / 2 },
      ],
    };
    const next = parseDrawing({
      ...cloneDrawing(drawing.value),
      version: 2,
      elements: [...drawing.value.elements, element],
    });
    await prepareDrawingImages(next.elements);
    if (version !== initialVersion) return;
    const before = snapshot();
    drawing.value = next;
    setSelection([element.id]);
    tool.value = 'select';
    branch.value = null;
    commit(before);
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Не удалось добавить фото.';
  } finally {
    URL.revokeObjectURL(url);
    busy.value = false;
  }
}
function openPhotoCrop() {
  if (locked.value || interacting.value || !selectedPhoto.value) return;
  cropError.value = '';
  croppingPhoto.value = selectedPhoto.value;
}
function closePhotoCrop() {
  croppingPhoto.value = null;
  void nextTick(() => cropButton.value?.focus({ preventScroll: true }));
}
async function cropSelectedPhoto(photo: DrawingElement) {
  const original = croppingPhoto.value;
  if (locked.value || !original || selectedPhoto.value !== original) return;
  const version = initialVersion;
  busy.value = true;
  cropError.value = '';
  try {
    const next = parseDrawing({
      ...drawing.value,
      elements: drawing.value.elements.map((item) => (item.id === photo.id ? photo : item)),
    });
    await prepareDrawingImages(next.elements);
    if (version !== initialVersion || selectedPhoto.value !== original || croppingPhoto.value !== original) {
      closePhotoCrop();
      return;
    }
    const before = snapshot();
    drawing.value = next;
    commit(before);
    closePhotoCrop();
  } catch (cause) {
    cropError.value = cause instanceof Error ? cause.message : 'Не удалось кадрировать фото.';
  } finally {
    busy.value = false;
  }
}
function flipSelectedPhoto(vertical = false) {
  const photo = selectedPhoto.value;
  if (locked.value || interacting.value || !photo) return;
  const before = snapshot();
  replaceSelected({
    ...photo,
    flip_x: !photo.flip_x,
    rotation: vertical ? ((photo.rotation + 360) % 360) - 180 : photo.rotation,
  });
  commit(before);
}
function scheduleRender() {
  if (frame) return;
  frame = requestAnimationFrame(() => {
    frame = 0;
    render();
  });
}
function pointFromEvent(event: Pick<MouseEvent, 'clientX' | 'clientY'>, clamp = false): Point {
  const rect = canvas.value!.getBoundingClientRect();
  const point = {
    x: ((event.clientX - rect.left) / rect.width) * 1024,
    y: ((event.clientY - rect.top) / rect.height) * 1024,
  };
  return clamp ? clampPoint(point) : point;
}
function clampPoint(point: Point): Point {
  return { x: Math.max(0, Math.min(1024, point.x)), y: Math.max(0, Math.min(1024, point.y)) };
}
function hitRadius(): number {
  return (11 * 1024) / Math.max(1, canvasWidth.value * zoom.value);
}
function near(a: Point, b: Point, radius = hitRadius()): boolean {
  return Math.hypot(a.x - b.x, a.y - b.y) <= radius;
}
function setTool(value: Tool) {
  if (locked.value || interacting.value || (value === 'pan' && (fixedSheet.value || zoom.value <= 1))) return;
  tool.value = value;
  if (value === 'marker') setSelection([]);
  branch.value = null;
  guides.value = [];
  snapLabel.value = null;
  error.value = '';
}
function capture(event: PointerEvent, value: Interaction) {
  interaction = value;
  interacting.value = true;
  viewport.value?.setPointerCapture(event.pointerId);
}
function endpointAt(point: Point) {
  for (const element of [...drawing.value.elements].reverse()) {
    if (element.kind === 'ellipse') {
      const bounds = elementBounds(element),
        center = boundsCenter(bounds);
      const local = rotatePoint(point, center, -element.rotation);
      const angle = Math.atan2((local.y - center.y) / bounds.height, (local.x - center.x) / bounds.width);
      const rim = worldPoint(
        {
          x: center.x + (Math.cos(angle) * bounds.width) / 2,
          y: center.y + (Math.sin(angle) * bounds.height) / 2,
        },
        element,
      );
      if (near(rim, point)) return { element, index: 1, point: rim, segment: undefined };
      continue;
    }
    if (!['line', 'curve'].includes(element.kind)) continue;
    for (const index of [element.points.length - 1, 0]) {
      const endpoint = worldPoint(element.points[index], element);
      if (near(endpoint, point)) {
        const adjacent = worldPoint(element.points[index === 0 ? 1 : index - 1], element);
        return { element, index, point: endpoint, segment: [adjacent, endpoint] as [Point, Point] };
      }
    }
  }
  return null;
}
function elementAt(point: Point) {
  const ctx = canvas.value!.getContext('2d')!;
  return [...drawing.value.elements]
    .reverse()
    .find((item) => hitElement(ctx, item, point, drawing.value.smoothing, hitRadius() / 2));
}
function mirroredCurrent(): DrawingElement | null {
  if (!current.value || interaction?.mirrorAxis === undefined || !interaction.mirrorId) return null;
  const mirrored = mirrorElement(current.value, interaction.mirrorAxis, interaction.mirrorId);
  return current.value.points.every((point, index) => near(point, mirrored.points[index], 0.001))
    ? null
    : mirrored;
}
function limitDrawPoint(point: Point, state: Interaction): Point {
  const margin = (state.element?.width ?? brushWidth.value) / 2 + 1;
  const low =
    state.mirrorAxis === undefined ? margin : Math.max(margin, 2 * state.mirrorAxis - 1024 + margin);
  const high =
    state.mirrorAxis === undefined ? 1024 - margin : Math.min(1024 - margin, 2 * state.mirrorAxis - margin);
  return { x: Math.max(low, Math.min(high, point.x)), y: Math.max(margin, Math.min(1024 - margin, point.y)) };
}
function snappedPoint(
  start: Point,
  end: Point,
  event: PointerEvent,
  previousSegment?: [Point, Point],
): Point {
  guides.value = [];
  snapLabel.value = null;
  if ((!snapping.value && !event.shiftKey) || event.altKey) return end;
  if (event.shiftKey) {
    end =
      Math.abs(end.x - start.x) < Math.abs(end.y - start.y)
        ? { x: start.x, y: end.y }
        : { x: end.x, y: start.y };
  }
  const result = snapLineEndpoint(start, end, {
    threshold: hitRadius() * 0.65,
    headCenter: headCenter.value,
    previousSegment,
  });
  guides.value = result.guides;
  snapLabel.value = result.label;
  return result.point;
}
function beginDrawing(
  event: PointerEvent,
  base: Interaction,
  kind: DrawingKind,
  start: Point,
  previousSegment?: [Point, Point],
  head = false,
) {
  const axis =
    symmetry.value && headCenter.value && ['line', 'curve'].includes(kind) ? headCenter.value.x : undefined;
  // A gesture on the symmetry axis needs only one element; check the actual pair on release.
  const copies = 1;
  const requiredPoints = kind === 'curve' ? 3 : ['line', 'ellipse'].includes(kind) ? 2 : 1;
  if (
    drawing.value.elements.length + copies > drawingLimits.elements ||
    drawingPointCount(drawing.value) + requiredPoints * copies > drawingLimits.points
  ) {
    error.value = 'Достигнут предел размера рисунка. Скачайте исходник или удалите лишние элементы.';
    return;
  }
  const marker = tool.value === 'marker';
  const color = marker ? markerColor.value : brushColor.value;
  const opacity = marker ? (100 - markerTransparency.value) / 100 : brushOpacity.value;
  const width = marker ? markerWidth.value : brushWidth.value;
  const element: DrawingElement = {
    id: uid(),
    kind,
    width: kind === 'eraser' ? Math.min(100, width * 4) : width,
    rotation: 0,
    ...(color !== '#111111' ? { color } : {}),
    ...(opacity !== 1 ? { opacity } : {}),
    points: Array.from({ length: requiredPoints }, () => ({ ...start })),
  };
  const state: Interaction = {
    ...base,
    mode: 'draw',
    start,
    element,
    previousSegment,
    head,
    mirrorAxis: axis,
    mirrorId: axis === undefined ? undefined : uid(),
  };
  if (axis !== undefined && !near(start, limitDrawPoint(start, state), 0.001)) {
    error.value =
      'От этой точки зеркальная линия выйдет за лист. Выберите другую точку или отключите симметрию.';
    return;
  }
  if (head) {
    const radius = 32,
      margin = radius + element.width / 2 + 1;
    const center = {
      x: Math.max(margin, Math.min(1024 - margin, start.x)),
      y: Math.max(margin, Math.min(1024 - margin, start.y)),
    };
    state.start = center;
    element.points = [
      { x: center.x - radius, y: center.y - radius },
      { x: center.x + radius, y: center.y + radius },
    ];
  }
  current.value = element;
  selectedId.value = null;
  capture(event, state);
  scheduleRender();
}
function begin(event: PointerEvent) {
  if (locked.value || interaction || !event.isPrimary || !canvas.value || ![0, 1, 2].includes(event.button))
    return;
  canvas.value.focus({ preventScroll: true });
  error.value = '';
  const point = pointFromEvent(event);
  const base: Interaction = { mode: 'pan', pointer: event.pointerId, start: point, before: snapshot() };
  if (tool.value === 'pan' || spacePan.value || event.button === 1) {
    if (fixedSheet.value || zoom.value <= 1 || event.button === 2) return;
    capture(event, { ...base, start: { x: event.clientX, y: event.clientY }, pan: { ...pan.value } });
    return;
  }
  if (event.button === 2) {
    if (!['asana', 'line', 'curve', 'select'].includes(tool.value)) return;
    const endpoint = endpointAt(point);
    if (endpoint) beginDrawing(event, base, 'line', endpoint.point, endpoint.segment);
    return;
  }
  if (tool.value === 'hand') {
    const found = elementAt(point);
    const bounds = groupBounds.value;
    const insideSelection =
      selectedElements.value.length > 0 &&
      point.x >= bounds.x &&
      point.x <= bounds.x + bounds.width &&
      point.y >= bounds.y &&
      point.y <= bounds.y + bounds.height;
    const selectionBefore = [...selectedIds.value];
    if (!found && !insideSelection) {
      setSelection([]);
      return;
    }
    if (found && (!selectedIds.value.includes(found.id) || selectedElements.value.length === 1)) {
      const elements = drawing.value.elements;
      // Older asana cards can represent one figure as separate, ungrouped strokes.
      const singleDrawing =
        !props.sketchbook &&
        elements.every((item) => !item.group_id && item.kind !== 'figure' && item.kind !== 'image');
      if (singleDrawing) setSelection(elements.map((item) => item.id));
      else toggleSelection(found);
    }
    capture(event, {
      ...base,
      mode: 'group-move',
      originals: JSON.parse(JSON.stringify(selectedElements.value)),
      selectionBefore,
    });
    return;
  }
  if (branch.value) {
    const next = branch.value;
    branch.value = null;
    beginDrawing(event, base, 'line', next.start, next.segment);
    if (interaction) move(event);
    return;
  }
  if (tool.value === 'lasso') {
    selectionPath.value = [point];
    capture(event, {
      ...base,
      mode: 'lasso',
      selectionBefore: [...selectedIds.value],
      additive: event.shiftKey || additiveSelection.value,
    });
    return;
  }
  if (tool.value === 'rotate') {
    const found = elementAt(point);
    if (found && !selectedIds.value.includes(found.id)) toggleSelection(found);
    if (multiple.value)
      capture(event, {
        ...base,
        mode: 'group-rotate',
        originals: JSON.parse(JSON.stringify(selectedElements.value)),
      });
    else if (selected.value)
      capture(event, { ...base, mode: 'rotate', original: JSON.parse(JSON.stringify(selected.value)) });
    return;
  }
  if (tool.value === 'select' && multiple.value) {
    if (rotateHandle.value && near(rotateHandle.value, point)) {
      capture(event, {
        ...base,
        mode: 'group-rotate',
        originals: JSON.parse(JSON.stringify(selectedElements.value)),
      });
      return;
    }
    const corner = corners.value.findIndex((p) => near(p, point));
    if (corner >= 0) {
      capture(event, {
        ...base,
        mode: 'group-resize',
        index: corner,
        originals: JSON.parse(JSON.stringify(selectedElements.value)),
      });
      return;
    }
  }
  if (tool.value === 'asana') {
    const grouped = elementAt(point);
    if (grouped?.group_id) {
      toggleSelection(grouped);
      tool.value = 'select';
      capture(event, {
        ...base,
        mode: 'group-move',
        originals: JSON.parse(JSON.stringify(selectedElements.value)),
      });
      return;
    }
    const endpoint = endpointAt(point);
    if (endpoint && endpoint.element.kind !== 'ellipse') {
      selectedId.value = endpoint.element.id;
      pointIndex.value = endpoint.index;
      capture(event, {
        ...base,
        mode: 'point',
        index: endpoint.index,
        original: JSON.parse(JSON.stringify(endpoint.element)),
      });
      return;
    }
    const head = drawing.value.elements.find((element) => element.kind === 'ellipse');
    if (head && Math.abs(elementBounds(head).width - elementBounds(head).height) < 1) {
      const center = boundsCenter(elementBounds(head));
      const radius = elementBounds(head).width / 2;
      if (Math.abs(Math.hypot(point.x - center.x, point.y - center.y) - radius) <= hitRadius()) {
        selectedId.value = head.id;
        capture(event, { ...base, mode: 'head-resize', original: JSON.parse(JSON.stringify(head)) });
        return;
      }
    }
  }
  if (tool.value === 'select' || tool.value === 'asana') {
    const element = selected.value;
    if (element && !event.shiftKey && !additiveSelection.value) {
      const node = editablePoints.value
        .map((handle) => ({ ...handle, distance: Math.hypot(handle.x - point.x, handle.y - point.y) }))
        .filter((handle) => handle.distance <= hitRadius())
        .sort((a, b) => a.distance - b.distance)[0];
      if (node) {
        pointIndex.value = node.index;
        capture(event, {
          ...base,
          mode: 'point',
          original: JSON.parse(JSON.stringify(element)),
          index: node.index,
        });
        return;
      }
      const handle = rotationHandle(element);
      if (near(handle, point)) {
        capture(event, { ...base, mode: 'rotate', original: JSON.parse(JSON.stringify(element)) });
        return;
      }
      const corner = selectionCorners(element).findIndex((handle) => near(handle, point));
      if (corner >= 0) {
        capture(event, {
          ...base,
          mode: 'resize',
          original: JSON.parse(JSON.stringify(element)),
          index: corner,
        });
        return;
      }
    }
    const found = elementAt(point);
    pointIndex.value = 0;
    const frame = selectionBounds(selectedElements.value);
    if (
      !found &&
      selectedElements.value.length &&
      !event.shiftKey &&
      !additiveSelection.value &&
      point.x >= frame.x &&
      point.x <= frame.x + frame.width &&
      point.y >= frame.y &&
      point.y <= frame.y + frame.height
    ) {
      if (multiple.value)
        capture(event, {
          ...base,
          mode: 'group-move',
          originals: JSON.parse(JSON.stringify(selectedElements.value)),
        });
      else capture(event, { ...base, mode: 'move', original: JSON.parse(JSON.stringify(selected.value)) });
      return;
    }
    if (found) {
      const additive = event.shiftKey || additiveSelection.value;
      if (additive || !selectedIds.value.includes(found.id)) toggleSelection(found, additive);
      if (additive) return;
      if (multiple.value)
        capture(event, {
          ...base,
          mode: 'group-move',
          originals: JSON.parse(JSON.stringify(selectedElements.value)),
        });
      else if (selected.value)
        capture(event, { ...base, mode: 'move', original: JSON.parse(JSON.stringify(selected.value)) });
      return;
    }
    if (tool.value === 'select') {
      selectionPath.value = [point, point, point, point];
      capture(event, {
        ...base,
        mode: 'box',
        selectionBefore: [...selectedIds.value],
        additive: event.shiftKey || additiveSelection.value,
      });
      return;
    }
    setSelection([]);
  }
  const head = tool.value === 'asana' && !drawing.value.elements.length;
  const kind =
    tool.value === 'asana' ? (head ? 'ellipse' : 'line') : tool.value === 'marker' ? 'pen' : tool.value;
  beginDrawing(event, base, kind as DrawingKind, clampPoint(point), undefined, head);
}
function replaceSelected(element: DrawingElement) {
  const index = drawing.value.elements.findIndex((item) => item.id === element.id);
  if (index >= 0) drawing.value.elements[index] = confineElement(element);
  scheduleRender();
}
function move(event: PointerEvent) {
  if (!interaction || interaction.pointer !== event.pointerId || !canvas.value) return;
  const state = interaction;
  if (state.mode === 'pan') {
    pan.value = constrainPan({
      x: state.pan!.x + event.clientX - state.start.x,
      y: state.pan!.y + event.clientY - state.start.y,
    });
    return;
  }
  const point = pointFromEvent(event);
  if (state.mode === 'box') {
    selectionPath.value = frameCorners({
      x: Math.min(state.start.x, point.x),
      y: Math.min(state.start.y, point.y),
      width: Math.abs(point.x - state.start.x),
      height: Math.abs(point.y - state.start.y),
    });
    return;
  }
  if (state.mode === 'lasso') {
    if (!near(selectionPath.value[selectionPath.value.length - 1], point, 2)) {
      if (selectionPath.value.length >= 512)
        selectionPath.value = selectionPath.value.filter((_, index) => index % 2 === 0);
      selectionPath.value.push(clampPoint(point));
    }
    return;
  }
  if (state.originals) {
    const bounds = selectionBounds(state.originals),
      center = boundsCenter(bounds);
    let result: DrawingElement[] = state.originals;
    if (state.mode === 'group-move')
      result = moveElements(state.originals, point.x - state.start.x, point.y - state.start.y);
    else if (state.mode === 'group-rotate') {
      let angle =
        ((Math.atan2(point.y - center.y, point.x - center.x) -
          Math.atan2(state.start.y - center.y, state.start.x - center.x)) *
          180) /
        Math.PI;
      if (event.shiftKey) angle = Math.round(angle / 15) * 15;
      else if (snapping.value && !event.altKey && Math.abs(angle - Math.round(angle / 90) * 90) <= 4)
        angle = Math.round(angle / 90) * 90;
      snapLabel.value = `${Math.round(angle)}°`;
      result = rotateElements(state.originals, angle, center);
    } else if (state.mode === 'group-resize') {
      const fixed = frameCorners(bounds)[(state.index! + 2) % 4];
      const factor = Math.max(
        0.03,
        Math.min(Math.abs(point.x - fixed.x) / bounds.width, Math.abs(point.y - fixed.y) / bounds.height),
      );
      result = fitElements(scaleElements(state.originals, factor, fixed));
    }
    replaceMany(result);
    return;
  }
  if (state.mode === 'draw') {
    const element = current.value!,
      end = limitDrawPoint(clampPoint(point), state);
    if (element.kind === 'pen' || element.kind === 'eraser') {
      if (
        element.points.length >= drawingLimits.strokePoints ||
        drawingPointCount(drawing.value) + element.points.length >= drawingLimits.points
      )
        return;
      if (!near(element.points[element.points.length - 1], end, 1)) element.points.push(end);
    } else if (state.head) {
      if (!state.headDragged && near(end, state.start, hitRadius() * 0.4)) return;
      state.headDragged = true;
      const radius = Math.max(
        3,
        Math.min(
          Math.hypot(end.x - state.start.x, end.y - state.start.y),
          state.start.x - element.width / 2 - 1,
          1024 - state.start.x - element.width / 2 - 1,
          state.start.y - element.width / 2 - 1,
          1024 - state.start.y - element.width / 2 - 1,
        ),
      );
      element.points = [
        { x: state.start.x - radius, y: state.start.y - radius },
        { x: state.start.x + radius, y: state.start.y + radius },
      ];
    } else if (element.kind === 'curve') {
      const dx = end.x - state.start.x,
        dy = end.y - state.start.y;
      element.points = [
        state.start,
        limitDrawPoint(
          { x: (state.start.x + end.x) / 2 - dy * 0.2, y: (state.start.y + end.y) / 2 + dx * 0.2 },
          state,
        ),
        end,
      ];
    } else {
      let destination = end;
      if (element.kind === 'line') {
        destination = snappedPoint(state.start, end, event, state.previousSegment);
        const limited = limitDrawPoint(destination, state);
        if (!near(limited, destination, 0.001)) {
          guides.value = [];
          snapLabel.value = null;
        }
        destination = limited;
      }
      if (element.kind === 'ellipse' && event.shiftKey) {
        const side = Math.min(Math.abs(end.x - state.start.x), Math.abs(end.y - state.start.y));
        destination = {
          x: state.start.x + Math.sign(end.x - state.start.x) * side,
          y: state.start.y + Math.sign(end.y - state.start.y) * side,
        };
      }
      element.points[1] = destination;
    }
    scheduleRender();
    return;
  }
  const original = state.original!;
  if (state.mode === 'move') {
    replaceSelected(moveElement(original, point.x - state.start.x, point.y - state.start.y));
  } else if (state.mode === 'rotate') {
    const center = boundsCenter(elementBounds(original));
    const angle =
      ((Math.atan2(point.y - center.y, point.x - center.x) -
        Math.atan2(state.start.y - center.y, state.start.x - center.x)) *
        180) /
      Math.PI;
    let rotation = original.rotation + angle;
    if (event.shiftKey) rotation = Math.round(rotation / 15) * 15;
    else if (snapping.value && !event.altKey && Math.abs(rotation - Math.round(rotation / 90) * 90) <= 4) {
      rotation = Math.round(rotation / 90) * 90;
    }
    snapLabel.value = `${Math.round(((rotation + 540) % 360) - 180)}°`;
    replaceSelected({ ...original, rotation: ((rotation + 540) % 360) - 180 });
  } else if (state.mode === 'point') {
    if (original.kind === 'pen') {
      const delta = rotatePoint(
        { x: point.x - state.start.x, y: point.y - state.start.y },
        { x: 0, y: 0 },
        -original.rotation,
      );
      const points = movePenAnchor(original.points, penAnchorIndices(original.points), state.index!, delta);
      replaceSelected(editPoints(original, points));
      return;
    }
    const world =
      original.kind === 'line'
        ? snappedPoint(
            worldPoint(original.points[state.index === 0 ? 1 : 0], original),
            clampPoint(point),
            event,
          )
        : point;
    const local = clampPoint(rotatePoint(world, boundsCenter(elementBounds(original)), -original.rotation));
    const points = original.points.map((previous, index) =>
      index === state.index
        ? original.kind === 'curve' && index === 1
          ? quadraticControlPoint(original.points[0], original.points[2], local)
          : local
        : { ...previous },
    );
    replaceSelected(editPoints(original, points));
  } else if (state.mode === 'head-resize') {
    const center = boundsCenter(elementBounds(original));
    const radius = Math.max(
      3,
      Math.min(
        Math.hypot(point.x - center.x, point.y - center.y),
        center.x - original.width / 2 - 1,
        1024 - center.x - original.width / 2 - 1,
        center.y - original.width / 2 - 1,
        1024 - center.y - original.width / 2 - 1,
      ),
    );
    replaceSelected({
      ...original,
      rotation: 0,
      points: [
        { x: center.x - radius, y: center.y - radius },
        { x: center.x + radius, y: center.y + radius },
      ],
    });
  } else if (state.mode === 'resize') {
    const bounds = elementBounds(original),
      center = boundsCenter(bounds);
    const local = rotatePoint(point, center, -original.rotation);
    const fixed = [
      { x: bounds.x + bounds.width, y: bounds.y + bounds.height },
      { x: bounds.x, y: bounds.y + bounds.height },
      { x: bounds.x, y: bounds.y },
      { x: bounds.x + bounds.width, y: bounds.y },
    ][state.index!];
    const scaleX = Math.max(0.03, Math.abs(local.x - fixed.x) / bounds.width);
    const scaleY = Math.max(0.03, Math.abs(local.y - fixed.y) / bounds.height);
    const sx = event.shiftKey ? Math.min(scaleX, scaleY) : scaleX,
      sy = event.shiftKey ? Math.min(scaleX, scaleY) : scaleY;
    const points = original.points.map((previous) =>
      clampPoint({ x: fixed.x + (previous.x - fixed.x) * sx, y: fixed.y + (previous.y - fixed.y) * sy }),
    );
    replaceSelected(editPoints(original, points));
  }
}
function finish(event?: PointerEvent) {
  if (!interaction || (event && event.pointerId !== interaction.pointer)) return;
  const state = interaction;
  if (state.mode === 'box' || state.mode === 'lasso') {
    const ids = drawing.value.elements
      .filter((e) => selectedByPolygon(e, selectionPath.value))
      .map((e) => e.id);
    setSelection(state.additive ? [...(state.selectionBefore ?? []), ...ids] : ids);
    if (selectedIds.value.length && state.mode === 'lasso') tool.value = 'select';
    selectionPath.value = [];
  }
  if (state.mode === 'draw' && current.value) {
    const element = current.value;
    const valid =
      ['pen', 'eraser'].includes(element.kind) ||
      Math.hypot(
        element.points[0].x - element.points[element.points.length - 1].x,
        element.points[0].y - element.points[element.points.length - 1].y,
      ) >= 2;
    if (valid) {
      const mirrored = mirroredCurrent();
      const additions = mirrored ? [element, mirrored] : [element];
      if (
        drawing.value.elements.length + additions.length > drawingLimits.elements ||
        drawingPointCount(drawing.value) + additions.reduce((sum, item) => sum + item.points.length, 0) >
          drawingLimits.points
      ) {
        error.value =
          'Для зеркальной пары не хватает места в исходнике. Удалите лишние элементы или отключите симметрию.';
      } else {
        if (element.color || element.opacity !== undefined) drawing.value.version = 2;
        drawing.value.elements.push(state.mirrorAxis === undefined ? confineElement(element) : element);
        if (mirrored) drawing.value.elements.push(mirrored);
        selectedId.value = element.id;
        pointIndex.value = element.points.length - 1;
        if (element.kind === 'curve') tool.value = 'select';
      }
    } else if (element.kind === 'line' && event?.type === 'pointerup') {
      branch.value = { start: state.start, segment: state.previousSegment };
    }
  }
  current.value = null;
  interaction = null;
  interacting.value = false;
  guides.value = [];
  snapLabel.value = null;
  releasePointer(state.pointer);
  if (!['pan', 'box', 'lasso'].includes(state.mode)) commit(state.before);
  scheduleRender();
}
function cancelInteraction(event?: PointerEvent) {
  if (!interaction || (event && event.pointerId !== interaction.pointer)) return;
  const state = interaction;
  if (state.mode === 'pan' && state.pan) pan.value = state.pan;
  if (state.original) replaceSelected(state.original);
  if (state.originals) replaceMany(state.originals);
  if (state.selectionBefore) setSelection(state.selectionBefore);
  selectionPath.value = [];
  current.value = null;
  interaction = null;
  interacting.value = false;
  guides.value = [];
  snapLabel.value = null;
  releasePointer(state.pointer);
  scheduleRender();
}
function releasePointer(pointer: number) {
  if (viewport.value?.hasPointerCapture(pointer)) viewport.value.releasePointerCapture(pointer);
}
function bendSelected(id = selectedId.value) {
  if (locked.value || interacting.value) return;
  const element = drawing.value.elements.find((item) => item.id === id);
  if (!element || !['line', 'curve'].includes(element.kind)) return;
  if (element.group_id) {
    error.value = 'Разгруппируйте рисунок, чтобы изменить изгиб отдельной линии.';
    return;
  }
  if (element.kind === 'line') {
    if (drawingPointCount(drawing.value) >= drawingLimits.points) {
      error.value = 'В рисунке достигнут предел числа точек.';
      return;
    }
    const before = snapshot();
    replaceSelected(lineToCurve(element));
    commit(before);
  }
  selectedId.value = element.id;
  pointIndex.value = 1;
  tool.value = 'select';
  branch.value = null;
}
function doubleClick(event: MouseEvent) {
  if (
    locked.value ||
    interacting.value ||
    !canvas.value ||
    !['asana', 'select', 'line', 'curve'].includes(tool.value)
  )
    return;
  const point = pointFromEvent(event);
  const element = [...drawing.value.elements].reverse().find((item) => {
    if (item.kind === 'curve') return near(curveMidpoint(item), point, hitRadius() * 1.5);
    if (item.kind !== 'line') return false;
    const a = worldPoint(item.points[0], item),
      b = worldPoint(item.points[1], item);
    return near({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }, point, hitRadius() * 1.5);
  });
  if (element) bendSelected(element.id);
}
function continueLine() {
  if (
    locked.value ||
    interacting.value ||
    !selected.value ||
    !['line', 'curve', 'ellipse'].includes(selected.value.kind)
  )
    return;
  const element = selected.value;
  if (element.kind === 'ellipse') {
    const bounds = elementBounds(element);
    branch.value = {
      start: worldPoint({ x: bounds.x + bounds.width / 2, y: bounds.y + bounds.height }, element),
    };
    tool.value = 'asana';
    canvas.value?.focus({ preventScroll: true });
    return;
  }
  const index = pointIndex.value === 0 ? 0 : element.points.length - 1;
  const endpoint = worldPoint(element.points[index], element);
  const adjacent = worldPoint(element.points[index === 0 ? 1 : index - 1], element);
  branch.value = { start: endpoint, segment: [adjacent, endpoint] };
  tool.value = 'asana';
  canvas.value?.focus({ preventScroll: true });
}
function clear() {
  if (locked.value || interacting.value || !drawing.value.elements.length) return;
  drawing.value.elements = [];
  selectedId.value = null;
  branch.value = null;
  tool.value = 'asana';
  commit();
}
function replaceMany(elements: DrawingElement[]) {
  const replacements = new Map(elements.map((e) => [e.id, e]));
  drawing.value.elements = drawing.value.elements.map((e) => replacements.get(e.id) ?? e);
  scheduleRender();
}
function cleanGroups() {
  const counts = new Map<string, number>();
  for (const element of drawing.value.elements)
    if (element.group_id) counts.set(element.group_id, (counts.get(element.group_id) ?? 0) + 1);
  for (const element of drawing.value.elements)
    if (element.group_id && (counts.get(element.group_id) ?? 0) < 2) delete element.group_id;
}
function removeSelected() {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  const ids = new Set(selectedIds.value);
  drawing.value.elements = drawing.value.elements.filter((e) => !ids.has(e.id));
  cleanGroups();
  setSelection([]);
  commit();
}
function duplicateSelected() {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  if (
    drawing.value.elements.filter((element) => element.kind === 'image').length +
      selectedElements.value.filter((element) => element.kind === 'image').length >
    drawingLimits.photos
  ) {
    error.value = 'На одном листе можно разместить до 12 фотографий.';
    return;
  }
  if (
    drawing.value.elements.length + selectedElements.value.length > drawingLimits.elements ||
    drawingPointCount(drawing.value) + selectedElements.value.reduce((n, e) => n + e.points.length, 0) >
      drawingLimits.points
  ) {
    error.value = 'Достигнут предел размера рисунка.';
    return;
  }
  const groups = new Map<string, string>();
  const copies = moveElements(
    selectedElements.value.map((e) => ({
      ...e,
      id: uid(),
      points: e.points.map((p) => ({ ...p })),
      ...(e.group_id
        ? { group_id: groups.get(e.group_id) ?? (groups.set(e.group_id, uid()), groups.get(e.group_id)) }
        : {}),
    })),
    24,
    24,
  );
  drawing.value.elements.push(...copies);
  setSelection(copies.map((e) => e.id));
  commit();
}
function groupSelected() {
  if (locked.value || interacting.value || selectedElements.value.length < 2) return;
  const id = uid();
  for (const element of selectedElements.value) element.group_id = id;
  drawing.value.version = 2;
  cleanGroups();
  commit();
}
function ungroupSelected() {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  for (const element of selectedElements.value) delete element.group_id;
  cleanGroups();
  commit();
}
function mirrorSelected() {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  const axis = boundsCenter(groupBounds.value).x;
  replaceMany(fitElements(selectedElements.value.map((e) => mirrorElement(e, axis, e.id))));
  commit();
}
function setColor(event: Event) {
  if (locked.value || interacting.value) return;
  brushColor.value = (event.target as HTMLInputElement).value.toLowerCase();
  if (selectedElements.value.length) {
    drawing.value.version = 2;
    replaceMany(selectedElements.value.map((e) => ({ ...e, color: brushColor.value })));
  }
  commit();
}
function addFigure() {
  if (locked.value || interacting.value) return;
  if (
    drawing.value.elements.length >= drawingLimits.elements ||
    drawingPointCount(drawing.value) + 15 > drawingLimits.points
  ) {
    error.value = 'Достигнут предел размера рисунка.';
    return;
  }
  const element: DrawingElement = {
    id: uid(),
    kind: 'figure',
    width: brushWidth.value,
    rotation: 0,
    ...(brushColor.value !== '#111111' ? { color: brushColor.value } : {}),
    ...(brushOpacity.value !== 1 ? { opacity: brushOpacity.value } : {}),
    points: [
      [512, 230],
      [512, 305],
      [460, 320],
      [408, 410],
      [358, 490],
      [564, 320],
      [616, 410],
      [666, 490],
      [512, 510],
      [480, 530],
      [455, 650],
      [435, 790],
      [544, 530],
      [569, 650],
      [589, 790],
    ].map(([x, y]) => ({ x, y })),
  };
  if (element.color || element.opacity !== undefined) drawing.value.version = 2;
  drawing.value.elements.push(element);
  selectedId.value = element.id;
  pointIndex.value = 0;
  tool.value = 'select';
  commit();
}
function setElementWidth(event: Event) {
  if (locked.value || !selected.value) return;
  replaceSelected({
    ...selected.value,
    width: Math.max(1, Math.min(100, Number((event.target as HTMLInputElement).value) || 1)),
  });
}
function setRotation(event: Event) {
  if (locked.value || !selected.value) return;
  replaceSelected({
    ...selected.value,
    rotation: Math.max(-360, Math.min(360, Number((event.target as HTMLInputElement).value) || 0)),
  });
}
function turnSelected() {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  replaceMany(rotateElements(selectedElements.value, 15));
  commit();
}
function resizeSelected(event: Event, axis: 'width' | 'height') {
  if (locked.value || interacting.value || !selected.value) return;
  if (!numericResize || numericResize.id !== selected.value.id || numericResize.axis !== axis) {
    if (numericResize) commit();
    numericResize = {
      id: selected.value.id,
      axis,
      original: JSON.parse(JSON.stringify(selected.value)),
      before: snapshot(),
    };
  }
  const text = (event.target as HTMLInputElement).value;
  if (!text || !Number.isFinite(Number(text)) || Number(text) < 1) return;
  // Each keystroke scales the geometry from the start of the field edit.
  // Intermediate values must not progressively flatten the original drawing.
  const original = numericResize.original,
    bounds = elementBounds(original);
  const value = Math.min(1024, Number(text));
  const scaleX = axis === 'width' ? value / bounds.width : 1;
  const scaleY = axis === 'height' ? value / bounds.height : 1;
  const points = original.points.map((point) =>
    clampPoint({
      x: bounds.x + (point.x - bounds.x) * scaleX,
      y: bounds.y + (point.y - bounds.y) * scaleY,
    }),
  );
  replaceSelected(editPoints(original, points));
}
function finishResize(event?: Event) {
  if (numericResize) {
    const state = numericResize;
    if (event && selected.value && state.id === selected.value.id)
      (event.target as HTMLInputElement).value = String(
        Math.round(elementBounds(selected.value)[state.axis]),
      );
    commit(state.before);
  }
}
function selectElement(event: Event) {
  if (locked.value || interacting.value) return;
  const id = (event.target as HTMLSelectElement).value;
  const element = drawing.value.elements.find((e) => e.id === id);
  if (additiveSelection.value && element) toggleSelection(element, true);
  else setSelection(id ? [id] : []);
  pointIndex.value = 0;
  if (tool.value !== 'rotate') tool.value = 'select';
  branch.value = null;
}
function nudge(dx: number, dy: number, node = false) {
  if (locked.value || interacting.value || !selectedElements.value.length) return;
  if (multiple.value) {
    replaceMany(moveElements(selectedElements.value, dx, dy));
    commit();
    return;
  }
  const original = selected.value!;
  if (node && editablePoints.value.length) {
    const index =
      editablePoints.value.find((point) => point.index === pointIndex.value)?.index ??
      editablePoints.value[0].index;
    const destination = rotatePoint({ x: dx, y: dy }, { x: 0, y: 0 }, -original.rotation);
    const points =
      original.kind === 'pen'
        ? movePenAnchor(
            original.points,
            editablePoints.value.map((point) => point.index),
            index,
            destination,
          )
        : original.points.map((point, position) => {
            if (position !== index) return point;
            const factor = original.kind === 'curve' && index === 1 ? 2 : 1;
            return clampPoint({ x: point.x + destination.x * factor, y: point.y + destination.y * factor });
          });
    replaceSelected(editPoints(original, points));
  } else replaceSelected(moveElement(original, dx, dy));
  commit();
}
function setZoom(next: number, anchor?: Point) {
  if (interacting.value || !viewport.value) return;
  const limited = Math.max(0.5, Math.min(4, next));
  if (fixedSheet.value) {
    zoom.value = limited;
    pan.value = {
      x: (viewport.value.clientWidth * (1 - limited)) / 2,
      y: (viewport.value.clientWidth * (1 - limited)) / 2,
    };
    return;
  }
  const focus = anchor ?? { x: viewport.value.clientWidth / 2, y: viewport.value.clientHeight / 2 };
  const ratio = limited / zoom.value;
  pan.value = constrainPan(
    { x: focus.x - (focus.x - pan.value.x) * ratio, y: focus.y - (focus.y - pan.value.y) * ratio },
    limited,
  );
  zoom.value = limited;
  if (zoom.value <= 1 && tool.value === 'pan') setTool('hand');
}
function constrainPan(position: Point, scale = zoom.value): Point {
  if (!viewport.value) return position;
  const width = canvasWidth.value * scale;
  const x = viewport.value.clientWidth - width,
    y = viewport.value.clientHeight - width;
  return {
    x: x >= 0 ? x / 2 : Math.max(x, Math.min(0, position.x)),
    y: y >= 0 ? y / 2 : Math.max(y, Math.min(0, position.y)),
  };
}
function resetView() {
  zoom.value = 1;
  pan.value = { x: 0, y: 0 };
  if (tool.value === 'pan') setTool('hand');
}
function wheel(event: WheelEvent) {
  if (fixedSheet.value || locked.value || interacting.value || !viewport.value) return;
  if (event.ctrlKey || event.metaKey) {
    event.preventDefault();
    const rect = viewport.value.getBoundingClientRect();
    setZoom(zoom.value * Math.exp(-event.deltaY * 0.005), {
      x: event.clientX - rect.left,
      y: event.clientY - rect.top,
    });
  } else if (zoom.value > 1) {
    event.preventDefault();
    pan.value = constrainPan({ x: pan.value.x - event.deltaX, y: pan.value.y - event.deltaY });
  }
}
function keydown(event: KeyboardEvent) {
  if (!props.active || locked.value || croppingPhoto.value || !root.value?.contains(document.activeElement))
    return;
  const target = event.target as HTMLElement;
  if (target.closest('input,textarea,select,[contenteditable="true"]')) return;
  const key = event.key.toLowerCase(),
    physicalKey = event.code.startsWith('Key') ? event.code.slice(3).toLowerCase() : key,
    command = event.ctrlKey || event.metaKey;
  if (key === 'escape') {
    event.preventDefault();
    event.stopPropagation();
    cancelInteraction();
    branch.value = null;
    selectedId.value = null;
    fullscreen.value = false;
    return;
  }
  if (interacting.value) return;
  if (command && physicalKey === 'z') {
    event.preventDefault();
    event.stopPropagation();
    event.shiftKey ? redo() : undo();
  } else if (command && physicalKey === 'y') {
    event.preventDefault();
    event.stopPropagation();
    redo();
  } else if (command && physicalKey === 'd') {
    event.preventDefault();
    duplicateSelected();
  } else if (['delete', 'backspace'].includes(key) && selectedElements.value.length) {
    event.preventDefault();
    removeSelected();
  } else if (key.startsWith('arrow') && selectedElements.value.length) {
    event.preventDefault();
    const amount = event.shiftKey ? 10 : 1;
    nudge(
      key === 'arrowleft' ? -amount : key === 'arrowright' ? amount : 0,
      key === 'arrowup' ? -amount : key === 'arrowdown' ? amount : 0,
      event.altKey,
    );
  } else if (command && physicalKey === 'a') {
    event.preventDefault();
    tool.value = 'select';
    setSelection(drawing.value.elements.map((e) => e.id));
  } else if (command && physicalKey === 'g') {
    event.preventDefault();
    event.shiftKey ? ungroupSelected() : groupSelected();
  } else if (
    !command &&
    !fixedSheet.value &&
    zoom.value > 1 &&
    event.code === 'Space' &&
    !target.closest('button,a,summary')
  ) {
    event.preventDefault();
    spacePan.value = true;
  } else if (!command && !event.altKey) {
    const shortcut: Record<string, Tool> = {
      a: 'asana',
      v: 'select',
      r: 'rotate',
      p: 'pen',
      e: 'eraser',
      l: 'line',
      c: 'curve',
      o: 'ellipse',
      h: 'hand',
      q: 'lasso',
    };
    if (physicalKey === 'b') {
      event.preventDefault();
      bendSelected();
    } else if (physicalKey === 'n') {
      event.preventDefault();
      continueLine();
    } else if (physicalKey === 's' && headCenter.value) {
      event.preventDefault();
      symmetry.value = !symmetry.value;
    } else if (shortcut[physicalKey]) {
      event.preventDefault();
      setTool(shortcut[physicalKey]);
    } else if (key === '+' || key === '=') {
      event.preventDefault();
      setZoom(zoom.value * 1.25);
    } else if (key === '-') {
      event.preventDefault();
      setZoom(zoom.value / 1.25);
    } else if (key === '0') {
      event.preventDefault();
      resetView();
    }
  }
}
function keyup(event: KeyboardEvent) {
  if (event.code === 'Space') spacePan.value = false;
}
function blur() {
  spacePan.value = false;
  finish();
}
function flushDraft() {
  if (interaction) finish();
  else if (props.sketchbook && initialized) commit();
  saveDraft();
}
async function exportDrawing(): Promise<{ file: File; drawing: DrawingDocument }> {
  if (locked.value) throw new Error('Редактор занят. Завершите текущее действие.');
  if (interaction) finish();
  commit();
  const source = parseDrawing(drawing.value);
  return { file: await exportDrawingDocument(source, props.context.name), drawing: source };
}
async function exportSelection(): Promise<{ file: File; drawing: DrawingDocument }> {
  if (locked.value || interacting.value || !selectedElements.value.length)
    throw new Error('Сначала выделите элементы рисунка.');
  const elements = normalizeSelection(
    selectedElements.value.map((element) => ({
      ...element,
      points: element.points.map((point) => ({ ...point })),
    })),
  );
  const source = parseDrawing({ ...cloneDrawing(drawing.value), elements });
  delete source.paper;
  return { file: await exportDrawingDocument(source, props.context.name), drawing: source };
}
async function apply(): Promise<boolean> {
  if (locked.value || interacting.value || !canvas.value) return false;
  commit();
  if (!drawing.value.elements.length) {
    error.value = 'Лист пуст. Нарисуйте асану или отмените очистку.';
    return false;
  }
  busy.value = true;
  error.value = '';
  try {
    const source = parseDrawing(drawing.value);
    const file = await exportDrawingDocument(source, props.context.name);
    appliedFingerprint = JSON.stringify(source);
    pendingCardSave = true;
    saveDraft();
    emit('image', file, source);
    updateDirty();
    return true;
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : 'Не удалось сохранить рисунок.';
    return false;
  } finally {
    busy.value = false;
  }
}
function exportSource() {
  if (locked.value || interacting.value) return;
  downloadJson(drawing.value, imageFileName(props.context.name).replace(/\.png$/, '-исходник.json'));
}
async function exportPng() {
  if (locked.value || interacting.value || !drawing.value.elements.length) return;
  busy.value = true;
  try {
    const source = parseDrawing(drawing.value);
    const file = await exportDrawingDocument(source, props.context.name),
      url = URL.createObjectURL(file);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = file.name;
    anchor.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : 'Не удалось скачать PNG.';
  } finally {
    busy.value = false;
  }
}
async function importSource(event: Event) {
  const input = event.target as HTMLInputElement,
    file = input.files?.[0];
  input.value = '';
  if (!file || locked.value || interacting.value) return;
  error.value = '';
  busy.value = true;
  try {
    if (file.size > 15 * 1024 * 1024) throw new Error('Файл больше 15 МБ.');
    const imported = parseDrawing(JSON.parse(await file.text()));
    if (drawing.value.elements.length && !window.confirm('Заменить текущий рисунок? Замену можно отменить.'))
      return;
    const before = snapshot();
    drawing.value = imported;
    selectedId.value = null;
    restoreCandidate.value = null;
    commit(before);
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : 'Не удалось открыть исходник.';
  } finally {
    busy.value = false;
  }
}
function close() {
  if (locked.value || interacting.value) return;
  saveDraft();
  fullscreen.value = false;
  emit('close');
}
function expand() {
  if (!locked.value && !interacting.value) fullscreen.value = true;
}
function collapse() {
  fullscreen.value = false;
}
watch(fixedSheet, (fixed) => {
  if (fixed) {
    spacePan.value = false;
    resetView();
  }
});
defineExpose({
  hasUnappliedChanges,
  discardDraft,
  apply,
  exportDrawing,
  exportSelection,
  flushDraft,
  expand,
  collapse,
});
onMounted(() => {
  render();
  window.addEventListener('keydown', keydown, true);
  window.addEventListener('keyup', keyup);
  window.addEventListener('blur', blur);
  window.addEventListener('beforeunload', flushDraft);
  window.addEventListener('pagehide', flushDraft);
});
onBeforeUnmount(() => {
  initialVersion++;
  canvasObserver?.disconnect();
  if (interaction) finish();
  if (draftTimer) saveDraft();
  if (frame) cancelAnimationFrame(frame);
  window.removeEventListener('keydown', keydown, true);
  window.removeEventListener('keyup', keyup);
  window.removeEventListener('blur', blur);
  window.removeEventListener('beforeunload', flushDraft);
  window.removeEventListener('pagehide', flushDraft);
});
</script>

<template>
  <div class="drawing-host">
    <DialogRoot v-model:open="fullscreen">
      <Teleport to="body" :disabled="!fullscreen">
        <DialogOverlay v-if="fullscreen" class="drawing-overlay" />
        <component
          :is="fullscreen ? DialogContent : 'div'"
          :key="fullscreen ? 'fullscreen-dialog' : 'embedded-editor'"
          v-bind="fullscreen ? { 'aria-describedby': undefined } : {}"
          @open-auto-focus.prevent
          @close-auto-focus.prevent
          @pointer-down-outside.prevent
        >
          <section
            ref="root"
            class="asana-drawing"
            :class="{ fullscreen }"
            aria-label="Редактор рисунка асаны"
          >
            <header class="drawing-header">
              <component :is="fullscreen ? DialogTitle : 'strong'" class="drawing-title"
                ><Pencil :size="17" /> {{ sketchbook ? 'Редактор листа' : 'Нарисовать асану' }}</component
              >
              <div class="toolbar">
                <button
                  type="button"
                  class="icon-btn"
                  :disabled="locked || interacting"
                  :title="fullscreen ? 'Свернуть редактор' : 'Развернуть редактор'"
                  :aria-label="fullscreen ? 'Свернуть редактор' : 'Развернуть редактор'"
                  @click="
                    fullscreen = !fullscreen;
                    resetView();
                  "
                >
                  <Maximize2 :size="18" />
                </button>
                <button
                  v-if="!sketchbook"
                  type="button"
                  class="btn btn-ghost drawing-close"
                  aria-label="Закрыть редактор рисунка"
                  :disabled="locked || interacting"
                  @click="close"
                >
                  <X :size="18" /><span>Закрыть</span>
                </button>
              </div>
            </header>
            <div v-if="restoreCandidate" class="draft-notice" role="status">
              <p>В этом браузере есть несохранённый рисунок.</p>
              <div class="toolbar">
                <button type="button" class="btn btn-secondary" :disabled="locked" @click="restoreDraft">
                  Восстановить черновик</button
                ><button type="button" class="btn btn-ghost" :disabled="locked" @click="ignoreDraft">
                  Удалить черновик
                </button>
              </div>
            </div>
            <div v-if="error" class="error-banner" role="alert">{{ error }}</div>
            <div v-if="draftError" class="draft-warning" role="alert">{{ draftError }}</div>
            <fieldset class="drawing-controls drawing-primary-controls" :disabled="locked || interacting">
              <div class="toolbar tools" aria-label="Инструменты рисунка">
                <button
                  v-for="item in tools.filter((item) => sketchbook || item.id !== 'marker')"
                  :key="item.id"
                  type="button"
                  class="tool-button"
                  :class="{ selected: tool === item.id }"
                  :title="item.hint"
                  :aria-pressed="tool === item.id"
                  @click="setTool(item.id)"
                >
                  <component :is="item.icon" :size="18" /><span>{{ item.label }}</span>
                </button>
                <button
                  type="button"
                  class="tool-button"
                  :class="{ selected: symmetry }"
                  :aria-pressed="symmetry"
                  :disabled="!headCenter"
                  title="Рисовать зеркальные линии относительно центра головы (S)"
                  @click="symmetry = !symmetry"
                >
                  <FlipHorizontal2 :size="18" /><span>Симметрия</span>
                </button>
                <button
                  type="button"
                  class="tool-button"
                  title="Добавить человечка с подвижными суставами"
                  @click="addFigure"
                >
                  <PersonStanding :size="18" /><span>Человечек</span>
                </button>
                <button type="button" class="tool-button" @click="photoInput?.click()">
                  <ImagePlus :size="18" /><span>Добавить фото</span>
                </button>
                <input
                  ref="photoInput"
                  type="file"
                  accept="image/png,image/jpeg,image/webp"
                  class="sr-only"
                  aria-label="Фотография для листа"
                  @change="addPhoto"
                />
              </div>
              <div v-if="tool === 'marker'" class="toolbar marker-options">
                <div class="marker-colors" role="group" aria-label="Цвет маркера">
                  <button
                    v-for="item in markerColors"
                    :key="item.color"
                    type="button"
                    class="marker-swatch"
                    :style="{ '--swatch-color': item.color }"
                    :aria-label="item.label"
                    :aria-pressed="markerColor === item.color"
                    :title="item.label"
                    @click="markerColor = item.color"
                  >
                    <Check v-if="markerColor === item.color" :size="16" aria-hidden="true" />
                  </button>
                </div>
                <div class="marker-ranges">
                  <label>
                    <span
                      >Прозрачность <output>{{ markerTransparency }}%</output></span
                    >
                    <input
                      v-model.number="markerTransparency"
                      type="range"
                      min="10"
                      max="90"
                      step="5"
                      aria-label="Прозрачность маркера"
                    />
                  </label>
                  <label>
                    <span
                      >Толщина <output>{{ markerWidth }}</output></span
                    >
                    <input
                      v-model.number="markerWidth"
                      type="range"
                      min="16"
                      max="100"
                      step="2"
                      aria-label="Толщина маркера"
                    />
                  </label>
                </div>
              </div>
              <div
                v-if="sketchbook && selectedPhoto && showSelection"
                class="toolbar photo-actions"
                role="group"
                aria-label="Выбранное фото"
              >
                <button ref="cropButton" type="button" class="btn btn-secondary" @click="openPhotoCrop">
                  <Crop :size="16" /> Кадрировать
                </button>
                <button type="button" class="btn btn-secondary" @click="flipSelectedPhoto()">
                  <FlipHorizontal2 :size="16" /> Отразить горизонтально
                </button>
                <button type="button" class="btn btn-secondary" @click="flipSelectedPhoto(true)">
                  <FlipVertical2 :size="16" /> Отразить вертикально
                </button>
              </div>
            </fieldset>
            <DrawingPhotoCrop
              v-if="croppingPhoto"
              :photo="croppingPhoto"
              :busy="busy"
              :save-error="cropError"
              @apply="cropSelectedPhoto"
              @close="closePhotoCrop"
            />
            <details
              class="disclosure drawing-properties"
              :open="propertiesOpen"
              @toggle="propertiesOpen = ($event.target as HTMLDetailsElement).open"
            >
              <summary>
                <span class="disclosure-icon"><SlidersHorizontal /></span
                ><span class="disclosure-copy"><strong>Параметры и слои</strong></span>
              </summary>
              <div class="disclosure-body drawing-properties-body">
                <fieldset class="drawing-controls" :disabled="locked || interacting">
                  <div class="settings-row">
                    <label v-if="tool !== 'marker'"
                      >Цвет<input
                        type="color"
                        :value="brushColor"
                        aria-label="Цвет штриха и выделенных элементов"
                        @change="setColor"
                    /></label>
                    <label v-if="tool !== 'marker'"
                      >Толщина <output>{{ brushWidth }}</output
                      ><input v-model.number="brushWidth" type="range" min="1" max="25" @change="commit()"
                    /></label>
                    <label
                      >Сглаживание <output>{{ drawing.smoothing }}%</output
                      ><input
                        v-model.number="drawing.smoothing"
                        aria-label="Сглаживание штриха"
                        type="range"
                        min="0"
                        max="100"
                        @input="scheduleRender"
                        @change="commit()"
                    /></label>
                    <label v-if="tool !== 'marker'"
                      >Прозрачность <output>{{ 100 - opacityValue }}%</output
                      ><input
                        type="range"
                        min="0"
                        max="100"
                        :value="100 - opacityValue"
                        aria-label="Прозрачность выделенных элементов и новых штрихов"
                        @input="setOpacity(100 - Number(($event.target as HTMLInputElement).value))"
                        @change="commit()"
                    /></label>
                  </div>
                  <label class="snap-setting"
                    ><input v-model="snapping" type="checkbox" /> Привязка к осям и углам 90°
                    <span class="muted">Alt — временно отключить</span>
                  </label>
                </fieldset>
                <fieldset class="paper-tools" :disabled="locked || interacting">
                  <legend><Layers :size="17" /> Слои</legend>
                  <label
                    >Подложка листа<AppSelect
                      class="select"
                      :value="paper.style"
                      @change="
                        updatePaper({
                          style: ($event.target as HTMLSelectElement).value as 'blank' | 'ruled' | 'grid',
                        })
                      "
                    >
                      <option value="blank">Без линий</option>
                      <option value="ruled">Линейка</option>
                      <option value="grid">Клетка</option>
                    </AppSelect></label
                  >
                  <label v-if="paper.style !== 'blank'"
                    >Яркость линий<input
                      type="range"
                      min="5"
                      max="70"
                      :value="paper.opacity * 100"
                      @change="
                        updatePaper({ opacity: Number(($event.target as HTMLInputElement).value) / 100 })
                      "
                  /></label>
                  <label v-if="paper.style !== 'blank'" class="check-label"
                    ><input
                      type="checkbox"
                      :checked="paper.print"
                      @change="updatePaper({ print: ($event.target as HTMLInputElement).checked })"
                    />Подложка в PNG и печати</label
                  >
                  <label class="check-label"
                    ><input v-model="fixedSheet" type="checkbox" @change="resetView" />Закрепить лист</label
                  >
                  <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="!selectedElements.length"
                    @click="orderSelection(false)"
                  >
                    На задний план
                  </button>
                  <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="!selectedElements.length"
                    @click="orderSelection(true)"
                  >
                    На передний план
                  </button>
                </fieldset>
                <label v-if="drawing.elements.length && showSelection" class="element-choice">
                  Выбрать элемент
                  <AppSelect
                    class="select"
                    :value="additiveSelection ? '' : selectedId || ''"
                    :disabled="locked || interacting"
                    @change="selectElement"
                  >
                    <option value="">Ничего не выбрано</option>
                    <option
                      v-for="(element, index) in drawing.elements"
                      :key="element.id"
                      :value="element.id"
                    >
                      {{ index + 1 }}. {{ kindNames[element.kind] }}
                    </option>
                  </AppSelect>
                </label>
                <div v-if="showSelection && drawing.elements.length" class="toolbar selection-actions">
                  <button
                    type="button"
                    class="btn btn-ghost"
                    :disabled="locked || interacting || !drawing.elements.length"
                    @click="setSelection(drawing.elements.map((e) => e.id))"
                  >
                    Выбрать всё
                  </button>
                  <button
                    type="button"
                    class="btn btn-ghost"
                    :disabled="locked || interacting || !selectedElements.length"
                    @click="setSelection([])"
                  >
                    Снять выделение
                  </button>
                  <label
                    ><input
                      v-model="additiveSelection"
                      type="checkbox"
                      :disabled="locked || interacting"
                    />Добавлять к выбору</label
                  >
                  <span v-if="selectedElements.length">Выбрано: {{ selectedElements.length }}</span>
                  <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="locked || interacting || selectedElements.length < 2"
                    @click="groupSelected"
                  >
                    Группировать
                  </button>
                  <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="locked || interacting || !selectedElements.some((e) => e.group_id)"
                    @click="ungroupSelected"
                  >
                    Разгруппировать
                  </button>
                  <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="locked || interacting || !selectedElements.length"
                    @click="mirrorSelected"
                  >
                    Отразить
                  </button>
                </div>
                <div v-if="multiple && showSelection" class="toolbar selection-actions">
                  <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="locked || interacting"
                    @click="duplicateSelected"
                  >
                    Копировать выбранное</button
                  ><button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="locked || interacting"
                    @click="turnSelected"
                  >
                    Повернуть на 15°</button
                  ><button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="locked || interacting"
                    @click="removeSelected"
                  >
                    Удалить выбранное
                  </button>
                  <button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть выбранное влево"
                    @click="nudge(-5, 0)"
                  >
                    ←</button
                  ><button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть выбранное вверх"
                    @click="nudge(0, -5)"
                  >
                    ↑</button
                  ><button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть выбранное вниз"
                    @click="nudge(0, 5)"
                  >
                    ↓</button
                  ><button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть выбранное вправо"
                    @click="nudge(5, 0)"
                  >
                    →
                  </button>
                </div>
              </div>
            </details>
            <div class="view-tools toolbar">
              <div class="toolbar history-tools">
                <button
                  type="button"
                  class="btn btn-secondary"
                  title="Отменить (Ctrl / ⌘ Z)"
                  aria-label="Отменить изменение"
                  :disabled="locked || interacting || !undoStack.length"
                  @click="undo"
                >
                  <Undo2 :size="19" /><span>Отменить</span>
                </button>
                <button
                  type="button"
                  class="btn btn-secondary"
                  title="Повторить (Ctrl / ⌘ Shift Z)"
                  aria-label="Повторить изменение"
                  :disabled="locked || interacting || !redoStack.length"
                  @click="redo"
                >
                  <Redo2 :size="19" /><span>Повторить</span>
                </button>
                <button
                  type="button"
                  class="icon-btn"
                  title="Очистить лист — действие можно отменить"
                  aria-label="Очистить рисунок"
                  :disabled="locked || interacting || !drawing.elements.length"
                  @click="clear"
                >
                  <Trash2 :size="18" />
                </button>
              </div>
              <button
                type="button"
                class="icon-btn"
                title="Уменьшить"
                aria-label="Уменьшить масштаб"
                :disabled="locked || interacting || zoom <= 0.5"
                @click="setZoom(zoom / 1.25)"
              >
                <Minus :size="18" />
              </button>
              <output aria-label="Масштаб">{{ Math.round(zoom * 100) }}%</output>
              <button
                type="button"
                class="icon-btn"
                title="Увеличить"
                aria-label="Увеличить масштаб"
                :disabled="locked || interacting || zoom >= 4"
                @click="setZoom(zoom * 1.25)"
              >
                <Plus :size="18" />
              </button>
              <button
                v-if="!fixedSheet && zoom > 1"
                type="button"
                class="btn"
                :class="tool === 'pan' ? 'btn-secondary' : 'btn-ghost'"
                title="Сдвиг увеличенного листа (пробел или средняя кнопка мыши)"
                :aria-pressed="tool === 'pan'"
                :disabled="locked || interacting"
                @click="setTool(tool === 'pan' ? 'hand' : 'pan')"
              >
                <Move :size="18" /> Сдвиг вида
              </button>
              <button
                type="button"
                class="btn btn-ghost"
                :disabled="locked || interacting"
                @click="resetView"
              >
                Весь лист
              </button>
              <span class="muted draft-status" role="status">{{
                dirty
                  ? 'Есть неприменённые изменения'
                  : drawing.elements.length
                    ? 'Рисунок применён'
                    : 'Пустой лист'
              }}</span>
            </div>
            <div
              ref="viewport"
              class="drawing-viewport"
              :class="{
                panning: tool === 'hand' || (!fixedSheet && zoom > 1 && (tool === 'pan' || spacePan)),
                selecting: tool === 'select' || tool === 'lasso',
                rotating: tool === 'rotate',
                drawing: !['select', 'lasso', 'rotate', 'hand', 'pan'].includes(tool),
              }"
              @pointerdown.prevent="begin"
              @pointermove.prevent="move"
              @pointerup="finish"
              @pointercancel="cancelInteraction"
              @lostpointercapture="cancelInteraction"
              @contextmenu.prevent
              @dblclick.prevent="doubleClick"
              @wheel="wheel"
            >
              <div class="drawing-surface" :style="surfaceStyle">
                <svg
                  v-if="selectionPath.length"
                  class="selection-overlay"
                  viewBox="0 0 1024 1024"
                  aria-hidden="true"
                >
                  <polygon
                    :points="selectionPath.map((p) => `${p.x},${p.y}`).join(' ')"
                    class="lasso-outline"
                  />
                </svg>
                <canvas
                  ref="canvas"
                  width="1024"
                  height="1024"
                  tabindex="0"
                  aria-label="Лист для рисунка. Рисуйте мышью или касанием. Выбранный элемент перемещается клавишами со стрелками."
                />
                <svg
                  v-if="(headCenter && (symmetry || tool === 'asana')) || guides.length || branch"
                  class="selection-overlay"
                  viewBox="0 0 1024 1024"
                  aria-hidden="true"
                >
                  <line
                    v-if="headCenter && (symmetry || tool === 'asana')"
                    :x1="headCenter.x"
                    :y1="headCenter.y"
                    :x2="headCenter.x"
                    y2="1024"
                    class="symmetry-axis"
                  />
                  <line
                    v-for="(guide, index) in guides"
                    :key="index"
                    :x1="guide.from.x"
                    :y1="guide.from.y"
                    :x2="guide.to.x"
                    :y2="guide.to.y"
                    class="snap-guide"
                  />
                  <circle
                    v-if="branch"
                    :cx="branch.start.x"
                    :cy="branch.start.y"
                    :r="hitRadius() * 0.75"
                    class="point-handle active"
                  />
                </svg>
                <svg
                  v-if="selectedElements.length && showSelection"
                  class="selection-overlay"
                  viewBox="0 0 1024 1024"
                  aria-hidden="true"
                >
                  <polygon :points="polygon" class="selection-box" />
                  <template v-if="tool !== 'hand'">
                    <line
                      v-if="rotateHandle"
                      :x1="(corners[0].x + corners[1].x) / 2"
                      :y1="(corners[0].y + corners[1].y) / 2"
                      :x2="rotateHandle.x"
                      :y2="rotateHandle.y"
                      class="selection-box"
                    />
                    <circle
                      v-if="rotateHandle"
                      :cx="rotateHandle.x"
                      :cy="rotateHandle.y"
                      :r="hitRadius() * 0.72"
                      class="rotate-handle"
                    />
                    <rect
                      v-for="(corner, index) in corners"
                      :key="`corner-${index}`"
                      :x="corner.x - hitRadius() * 0.55"
                      :y="corner.y - hitRadius() * 0.55"
                      :width="hitRadius() * 1.1"
                      :height="hitRadius() * 1.1"
                      class="resize-handle"
                    />
                    <polyline
                      v-if="selected?.kind === 'curve'"
                      :points="editablePoints.map((point) => `${point.x},${point.y}`).join(' ')"
                      class="curve-guide"
                    />
                    <circle
                      v-for="point in editablePoints"
                      :key="`point-${point.index}`"
                      :cx="point.x"
                      :cy="point.y"
                      :r="hitRadius() * 0.68"
                      class="point-handle"
                      :class="{ active: point.index === pointIndex }"
                    />
                  </template>
                </svg>
              </div>
              <output v-if="snapLabel" class="snap-status" role="status">{{ snapLabel }}</output>
            </div>
            <div
              v-if="$slots['selection-action'] && showSelection && selectedIds.length"
              class="drawing-transfer"
            >
              <slot name="selection-action" />
            </div>
            <p class="muted help" v-if="branch">
              Нажмите на место нового конца или потяните линию. Escape отменяет продолжение.
            </p>
            <p class="muted help" v-else-if="tool === 'asana' && !drawing.elements.length">
              Начните с головы: нажмите для круга или потяните, чтобы задать его размер. Затем рисуйте линии.
            </p>
            <p class="muted help" v-else-if="tool === 'asana'">
              Потяните для линии или нажмите её начало и конец. Левой кнопкой двигайте конец, правой —
              продолжайте линию от него. Двойной щелчок по середине включает изгиб. Край головы меняет её
              размер.
            </p>
            <p class="muted help" v-else-if="tool === 'select' || tool === 'lasso'">
              Обведите лассо, затем потяните выбранное внутри рамки. По пустому месту можно начать новое
              выделение. Shift или «Добавлять к выбору» расширяет выделение. Поворот и размер работают со всем
              выбранным; один жест можно отменить одним действием.
            </p>
            <p class="muted help" v-else-if="tool === 'rotate'">
              Выделите элемент и потяните вокруг него для поворота. Угол также можно задать в поле «Поворот».
              Shift — шаг 15°.
            </p>
            <p class="muted help" v-else-if="tool === 'curve'">
              Потяните от начала к концу. Затем двигайте среднюю точку, чтобы изменить изгиб.
            </p>
            <p class="muted help" v-else-if="tool === 'ellipse'">
              Потяните по диагонали для круга или эллипса. Shift сохраняет круглую форму.
            </p>
            <p class="muted help" v-else-if="tool === 'hand'">
              Потяните за фигуру, чтобы переместить её по листу. Одно перемещение можно отменить.
            </p>
            <p class="muted help" v-else-if="tool === 'pan'">
              Двигайте лист мышью или пальцем. Масштаб меняется кнопками «−» и «+».
            </p>
            <p class="muted help" v-else>
              Рисуйте мышью, пальцем или стилусом. Выберите «Выделение», чтобы двигать части рисунка и суставы
              человечка.
            </p>
            <fieldset
              v-if="selected && showSelection"
              class="selection-controls"
              :disabled="locked || interacting"
            >
              <legend>{{ kindNames[selected.kind] }}</legend>
              <div v-if="['line', 'curve', 'ellipse'].includes(selected.kind)" class="toolbar">
                <button
                  v-if="['line', 'curve'].includes(selected.kind)"
                  type="button"
                  class="btn btn-secondary"
                  @click="bendSelected()"
                  title="Изменить изгиб (B)"
                >
                  <Spline :size="16" />Изогнуть линию
                </button>
                <button
                  type="button"
                  class="btn btn-secondary"
                  @click="continueLine"
                  title="Новая линия от выбранного конца (N)"
                >
                  <Plus :size="16" />Продолжить линию
                </button>
              </div>
              <div class="selection-settings">
                <label
                  >Толщина элемента<input
                    type="number"
                    class="input"
                    min="1"
                    max="100"
                    :value="selected.width"
                    @input="setElementWidth"
                    @change="commit()"
                /></label>
                <label
                  >Поворот, °<input
                    type="number"
                    class="input"
                    min="-360"
                    max="360"
                    :value="Math.round(selected.rotation)"
                    @input="setRotation"
                    @change="commit()"
                /></label>
                <div class="toolbar">
                  <button
                    type="button"
                    class="icon-btn"
                    title="Повернуть на 15°"
                    aria-label="Повернуть элемент на 15 градусов"
                    @click="turnSelected"
                  >
                    <RotateCw :size="18" /></button
                  ><button
                    type="button"
                    class="icon-btn"
                    title="Копировать (Ctrl / ⌘ D)"
                    aria-label="Копировать элемент"
                    @click="duplicateSelected"
                  >
                    <Copy :size="18" /></button
                  ><button
                    type="button"
                    class="icon-btn"
                    title="Удалить (Delete)"
                    aria-label="Удалить элемент"
                    @click="removeSelected"
                  >
                    <Trash2 :size="18" />
                  </button>
                </div>
              </div>
              <div class="selection-settings">
                <label
                  >Ширина, px<input
                    class="input"
                    type="number"
                    min="1"
                    max="1024"
                    :value="Math.round(selectedBounds!.width)"
                    @input="resizeSelected($event, 'width')"
                    @change="finishResize"
                    @blur="finishResize"
                /></label>
                <label
                  >Высота, px<input
                    class="input"
                    type="number"
                    min="1"
                    max="1024"
                    :value="Math.round(selectedBounds!.height)"
                    @input="resizeSelected($event, 'height')"
                    @change="finishResize"
                    @blur="finishResize"
                /></label>
                <div class="toolbar" aria-label="Переместить элемент">
                  <button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть элемент влево"
                    @click="nudge(-5, 0)"
                  >
                    ←
                  </button>
                  <button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть элемент вверх"
                    @click="nudge(0, -5)"
                  >
                    ↑
                  </button>
                  <button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть элемент вниз"
                    @click="nudge(0, 5)"
                  >
                    ↓
                  </button>
                  <button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть элемент вправо"
                    @click="nudge(5, 0)"
                  >
                    →
                  </button>
                </div>
              </div>
              <div v-if="editablePoints.length" class="joint-controls">
                <label
                  >Точка<AppSelect v-model.number="pointIndex" class="select">
                    <option v-for="(point, index) in editablePoints" :key="point.index" :value="point.index">
                      {{ selected.kind === 'pen' ? `Точка ${index + 1}` : pointNames[point.index] }}
                    </option>
                  </AppSelect></label
                >
                <div class="toolbar">
                  <button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть точку влево"
                    @click="nudge(-5, 0, true)"
                  >
                    ←</button
                  ><button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть точку вверх"
                    @click="nudge(0, -5, true)"
                  >
                    ↑</button
                  ><button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть точку вниз"
                    @click="nudge(0, 5, true)"
                  >
                    ↓</button
                  ><button
                    type="button"
                    class="nudge-button"
                    aria-label="Сдвинуть точку вправо"
                    @click="nudge(5, 0, true)"
                  >
                    →
                  </button>
                </div>
              </div>
              <p class="muted help">
                Квадраты меняют размер, верхний кружок — поворот. Стрелки клавиатуры двигают элемент; Alt +
                стрелки — выбранную точку, Shift — шаг 10.
              </p>
            </fieldset>
            <footer class="drawing-footer">
              <div class="toolbar file-tools">
                <button
                  type="button"
                  class="btn btn-secondary"
                  :disabled="locked || interacting"
                  @click="exportSource"
                >
                  <Download :size="16" />Исходник
                </button>
                <button
                  type="button"
                  class="btn btn-secondary"
                  :disabled="locked || interacting"
                  @click="importInput?.click()"
                >
                  <Upload :size="16" />Открыть
                </button>
                <button
                  type="button"
                  class="btn btn-secondary"
                  :disabled="locked || interacting || !drawing.elements.length"
                  @click="exportPng"
                >
                  <Download :size="16" />PNG
                </button>
              </div>
              <input
                ref="importInput"
                type="file"
                accept="application/json,.json"
                hidden
                @change="importSource"
              />
              <button
                type="button"
                class="btn btn-primary"
                :disabled="locked || interacting || !drawing.elements.length"
                @click="apply"
              >
                <Check :size="17" />{{
                  busy ? 'Сохраняем…' : sketchbook ? 'Сохранить рисунок' : 'Использовать рисунок'
                }}
              </button>
            </footer>
            <p v-if="sketchbook" class="muted help">
              Изменения листа сохраняются автоматически. Кнопка «Сохранить» применяет их сразу; исходник
              позволяет продолжить редактирование.
            </p>
            <p v-else class="muted help">
              Кнопка «Использовать рисунок» обновит изображение карточки. Для сохранения на сайте нажмите
              «Сохранить» или «Создать карточку» в форме. Исходник позволяет продолжить редактирование.
            </p>
          </section>
        </component>
      </Teleport>
    </DialogRoot>
  </div>
</template>

<style scoped>
.paper-tools {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  padding: 14px;
  border: 1px solid var(--line);
  border-radius: 18px;
}
.paper-tools legend {
  display: flex;
  align-items: center;
  gap: 7px;
  padding: 0 6px;
  font-weight: 600;
  font-size: 14px;
}
.paper-tools > label:not(.check-label) {
  display: grid;
  gap: 6px;
  font-size: 13px;
}
.paper-tools .check-label {
  min-height: 44px;
}

.lasso-outline {
  fill: color-mix(in srgb, var(--accent) 9%, transparent);
  stroke: var(--accent-dark);
  stroke-width: 2;
  stroke-dasharray: 8 5;
  vector-effect: non-scaling-stroke;
}
.selection-actions {
  padding: 8px 0;
  font-size: 0.8rem;
}
.selection-actions label {
  display: flex;
  align-items: center;
  gap: 5px;
}
.selection-overlay {
  z-index: 2;
}
.drawing-host {
  min-width: 0;
  width: 100%;
}
.drawing-properties-body {
  display: grid;
  gap: 16px;
}
.asana-drawing {
  border: 1px solid var(--line);
  border-radius: var(--panel-radius);
  background: #fff;
  padding: var(--panel-padding);
  display: flex;
  flex-direction: column;
  gap: 20px;
  min-width: 0;
  box-shadow: var(--panel-shadow);
}
.drawing-header,
.drawing-title,
.toolbar {
  display: flex;
  align-items: center;
  gap: 7px;
  flex-wrap: wrap;
}
.asana-drawing .toolbar {
  margin-bottom: 0;
}
.drawing-header {
  justify-content: space-between;
}
.drawing-title {
  font-size: 19px;
  margin: 0;
  font-weight: 650;
  letter-spacing: -0.025em;
}
.drawing-controls {
  border: 0;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 12px;
  min-width: 0;
}
.marker-options {
  padding: 6px 0;
  column-gap: 18px;
}
.marker-colors {
  display: flex;
  flex-wrap: wrap;
  gap: 2px;
}
.marker-swatch {
  display: grid;
  position: relative;
  place-items: center;
  width: 44px;
  height: 44px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: transparent;
  color: var(--text);
}
.marker-swatch::before {
  content: '';
  position: absolute;
  inset: 5px;
  background: var(--swatch-color);
  border: 1px solid rgb(0 0 0 / 12%);
  border-radius: 50%;
}
.marker-swatch[aria-pressed='true']::before {
  border-color: var(--accent-dark);
}
.marker-swatch svg {
  position: relative;
}
.marker-ranges {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.marker-ranges label {
  display: grid;
  gap: 3px;
  color: var(--muted);
  font-size: 13px;
}
.marker-ranges input {
  width: 135px;
  min-height: 28px;
  margin: 0;
  accent-color: var(--accent-dark);
}
.photo-actions .btn {
  min-height: 44px;
}
.tool-button {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  min-width: 64px;
  min-height: var(--control-height);
  border: 1px solid var(--line);
  border-radius: 16px;
  background: var(--glass);
  padding: 8px 12px;
  color: var(--text);
  font-size: 12px;
  cursor: pointer;
  box-shadow: inset 0 1px 0 #fff;
  font-weight: 550;
}
.tool-button.selected {
  border-color: var(--accent);
  color: var(--accent-dark);
  background: var(--accent-soft);
}
.tool-button:focus-visible,
.nudge-button:focus-visible {
  outline: 3px solid color-mix(in srgb, var(--accent) 44%, transparent);
  outline-offset: 2px;
}
.tool-button:disabled {
  opacity: 0.5;
  cursor: default;
}
.settings-row {
  display: grid;
  grid-template-columns: 90px repeat(3, minmax(0, 1fr));
  gap: 16px;
  align-items: center;
}
.settings-row label {
  display: grid;
  grid-template-columns: 1fr auto;
  gap: 5px;
  font-size: 0.78rem;
}
.settings-row input {
  width: 100%;
  grid-column: 1 / -1;
  accent-color: var(--accent);
}
.settings-row input[type='color'] {
  width: 44px;
  height: 44px;
  padding: 3px;
  border: 1px solid var(--line);
  border-radius: var(--field-radius);
  background: white;
}
.history-tools {
  grid-column: 1 / -1;
}
.snap-setting {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 7px;
  font-size: 0.77rem;
}
.snap-setting input {
  accent-color: var(--accent);
}
.snap-setting .muted {
  font-size: 0.72rem;
}
.rotating {
  cursor: grab;
}
.snap-status {
  position: absolute;
  top: 8px;
  left: 8px;
  padding: 5px 9px;
  border: 1px solid var(--line);
  border-radius: 7px;
  color: var(--accent-dark);
  background: #fff;
  font-size: 0.75rem;
  pointer-events: none;
}
.symmetry-axis,
.snap-guide {
  fill: none;
  stroke: var(--muted);
  stroke-width: 1;
  stroke-dasharray: 6 5;
  vector-effect: non-scaling-stroke;
}
.snap-guide {
  stroke: var(--accent-dark);
  stroke-width: 2;
}
.help {
  font-size: 0.77rem;
  line-height: 1.5;
  margin: 0;
}
.view-tools {
  gap: 5px;
}
.view-tools output {
  font-size: 0.78rem;
  min-width: 42px;
  text-align: center;
}
.draft-status {
  font-size: 0.7rem;
  margin-left: auto;
}
.drawing-viewport {
  position: relative;
  overflow: hidden;
  width: 100%;
  aspect-ratio: 1;
  flex: 0 0 auto;
  align-self: flex-start;
  border: 1px solid var(--line);
  border-radius: var(--field-radius);
  background-color: var(--surface-soft);
  touch-action: none;
}
.drawing-surface {
  width: 100%;
  position: relative;
  transform-origin: 0 0;
}
canvas {
  display: block;
  width: 100%;
  aspect-ratio: 1;
  background: #fff;
  outline: none;
}
canvas:focus-visible {
  box-shadow: inset 0 0 0 3px color-mix(in srgb, var(--accent) 44%, transparent);
}
.panning {
  cursor: grab;
}
.panning:active {
  cursor: grabbing;
}
.selecting {
  cursor: default;
}
.drawing {
  cursor: crosshair;
}
.selection-overlay {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  pointer-events: none;
  overflow: visible;
}
.selection-box {
  fill: none;
  stroke: var(--accent-dark);
  stroke-width: 1.5;
  vector-effect: non-scaling-stroke;
  stroke-dasharray: 5 3;
}
.resize-handle,
.rotate-handle {
  fill: #fff;
  stroke: var(--accent-dark);
  stroke-width: 1.5;
  vector-effect: non-scaling-stroke;
}
.point-handle {
  fill: #fff;
  stroke: var(--accent-dark);
  stroke-width: 1.5;
  vector-effect: non-scaling-stroke;
}
.point-handle.active {
  fill: var(--accent-soft);
  stroke: var(--accent-dark);
  stroke-width: 2;
}
.curve-guide {
  fill: none;
  stroke: var(--muted);
  stroke-width: 1;
  stroke-dasharray: 3 4;
  vector-effect: non-scaling-stroke;
}
.selection-controls {
  border: 1px solid var(--line);
  border-radius: var(--field-radius);
  padding: 16px;
  margin: 0;
  display: grid;
  gap: 10px;
  min-width: 0;
  background: var(--surface-soft);
}
.selection-controls legend {
  font-size: 0.8rem;
  padding: 0 5px;
  color: var(--accent-dark);
}
.element-choice {
  display: grid;
  gap: 5px;
  font-size: 0.75rem;
}
.element-choice .select {
  padding: 6px 10px;
  font-size: 0.8rem;
}
.selection-settings {
  display: grid;
  grid-template-columns: 1fr 1fr auto;
  gap: 10px;
  align-items: end;
}
.selection-settings label,
.joint-controls label {
  display: grid;
  gap: 5px;
  font-size: 0.75rem;
  min-width: 0;
}
.selection-settings .input {
  padding: 6px 8px;
  width: 100%;
  min-width: 0;
}
.joint-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: 10px;
}
.joint-controls .select {
  padding: 6px 10px;
  font-size: 0.8rem;
}
.nudge-button {
  width: 44px;
  height: 44px;
  border: 1px solid var(--line);
  border-radius: 999px;
  background: var(--glass);
  color: var(--accent-dark);
  cursor: pointer;
}
.drawing-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 10px;
  border-top: 1px solid var(--line);
  padding-top: 12px;
}
.file-tools .btn {
  font-size: 0.76rem;
  padding: 8px 10px;
}
.draft-notice {
  background: var(--accent-soft);
  border: 1px solid var(--line);
  border-radius: var(--field-radius);
  padding: 10px;
}
.draft-notice p {
  margin: 0 0 8px;
  font-size: 0.8rem;
}
.draft-warning {
  font-size: 0.8rem;
  line-height: 1.5;
  background: #fff5d8;
  border: 1px solid #efdc9d;
  border-radius: 8px;
  padding: 10px;
}
.fullscreen {
  position: fixed;
  inset: 12px;
  z-index: 151;
  overflow: auto;
  border: 1px solid var(--line);
  box-shadow: 0 12px 70px color-mix(in srgb, var(--text) 25%, transparent);
  display: flex;
  align-items: stretch;
}
.drawing-overlay {
  position: fixed;
  inset: 0;
  z-index: 150;
  background: color-mix(in srgb, var(--text) 40%, transparent);
}
.fullscreen .drawing-viewport {
  width: min(100%, 68vh);
  align-self: center;
}
@media (max-width: 480px) {
  .asana-drawing {
    padding: var(--panel-padding);
    gap: 16px;
  }
  .tools {
    gap: 5px;
    flex-wrap: nowrap;
    overflow-x: auto;
    padding: 4px 2px 8px;
    overscroll-behavior-x: contain;
  }
  .tool-button {
    min-width: 48px;
    padding: 6px;
    min-height: 48px;
    flex-shrink: 0;
    white-space: nowrap;
  }
  .settings-row {
    grid-template-columns: 1fr 1fr;
  }
  .history-tools {
    grid-column: 1 / -1;
  }
  .draft-status {
    flex-basis: 100%;
    margin-left: 0;
  }
  .selection-settings {
    grid-template-columns: 1fr 1fr;
  }
  .selection-settings .toolbar {
    grid-column: 1 / -1;
  }
  .drawing-header {
    flex-wrap: nowrap;
    align-items: center;
  }
  .drawing-title {
    min-width: 0;
    font-size: 16px;
    gap: 5px;
  }
  .drawing-header > .toolbar {
    flex-shrink: 0;
    flex-wrap: nowrap;
    gap: 0;
  }
  .drawing-close {
    padding: 0;
    width: 44px;
    min-width: 44px;
  }
  .drawing-close > span,
  .history-tools .btn > span {
    display: none;
  }
  .history-tools .btn {
    width: 44px;
    min-width: 44px;
    padding: 0;
  }
  .drawing-properties > summary {
    min-height: 44px;
    padding: 6px 12px;
    font-size: 13px;
  }
  .drawing-properties .disclosure-icon {
    width: 28px;
    height: 28px;
  }
  .view-tools {
    gap: 2px;
  }
  .view-tools .history-tools {
    margin-right: auto;
  }
}
@media (max-width: 760px) {
  .asana-drawing {
    gap: 12px;
  }
  .drawing-header,
  .draft-notice,
  .draft-warning,
  .error-banner,
  .drawing-primary-controls {
    order: -2;
  }
  .drawing-viewport,
  .drawing-transfer {
    order: -1;
  }
  .fullscreen {
    inset: max(5px, var(--app-safe-top)) max(5px, var(--app-safe-right)) auto max(5px, var(--app-safe-left));
    height: calc(
      min(100dvh, var(--visual-viewport-height, 100dvh), var(--mini-app-height, 100dvh)) -
        max(5px, var(--app-safe-top)) - max(5px, var(--app-safe-bottom))
    );
    padding: 14px;
    gap: 10px;
  }
  .fullscreen .drawing-viewport {
    width: min(100%, 56dvh);
  }
}
</style>
