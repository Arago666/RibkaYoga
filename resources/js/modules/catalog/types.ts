export interface Category {
  id: string;
  name: string;
  revision: number;
  dimension?: import('./facets').Dimension | null;
  system_key?: string | null;
}
export type LibraryImageStyle = 'original' | 'volume';
export type AsanaLibrary = 'common' | 'personal';
export function libraryQuery(library: AsanaLibrary | 'all' = 'personal', workspaceId?: string): string {
  return new URLSearchParams({ library, ...(workspaceId ? { workspace_id: workspaceId } : {}) }).toString();
}
export interface AsanaDisplayImage {
  image_url: string;
  thumbnail_url: string;
  style: LibraryImageStyle;
  available: boolean;
}
export interface Asana {
  library?: AsanaLibrary;
  can_edit?: boolean;
  workspace_id?: string;
  pose_source?: import('./pose/scene').PoseSource | null;
  illustration_variant_id?: string | null;
  id: string;
  name: string;
  alternate_name?: string | null;
  variant_source?: 'source-sheet' | 'reference';
  information_description?: string | null;
  benefits?: string[];
  aliases: string[];
  description: string | null;
  categories: Category[];
  image_url: string;
  thumbnail_url: string;
  display_image?: AsanaDisplayImage;
  image_asset_id: string;
  revision: number;
  archived_at: string | null;
  collection_ids?: string[];
  relations?: AsanaRelation[];
  drawing_source?: DrawingDocument | null;
  sanskrit_cyrillic?: string | null;
  sanskrit_latin?: string | null;
  steps?: string[];
  teacher_cues?: string[];
  equipment?: string[];
  precautions?: string[];
  adaptations?: string[];
  editorial?: { author?: string; source?: string; reviewed?: boolean; review_note?: string };
  has_bind?: boolean | null;
  classification_status?: 'unreviewed' | 'partial' | 'reviewed';
  facet_assignments?: import('./facets').FacetAssignments;
  facet_values?: import('./facets').FacetValue[];
  favorite?: boolean;
}
export interface AsanaCopy {
  origin?: 'archive' | 'snapshot';
  id: string;
  name: string;
  workspace_id: string;
  image_url: string;
  drawing_source: DrawingDocument | null;
  source?: Asana;
}
export type RelationKind = 'simpler' | 'harder' | 'preparation' | 'follow_up' | 'compensation' | 'variation';
export interface AsanaRelation {
  asana_id: string;
  kind: RelationKind;
  name: string;
  image_url?: string;
  archived_at?: string | null;
}
export const relationLabels: Record<RelationKind, string> = {
  simpler: 'Упрощение',
  harder: 'Усложнение',
  preparation: 'Подводящее упражнение',
  follow_up: 'Последующий вариант',
  compensation: 'Компенсация',
  variation: 'Другой вариант',
};
export function categoryColor(name: string): string {
  const value = name.toLocaleLowerCase('ru').replaceAll('ё', 'е');
  return value === 'лежа'
    ? '#d95d5d'
    : value === 'сидя'
      ? '#52a85c'
      : value === 'стоя'
        ? '#e5b83d'
        : '#81947a';
}
export interface Page<T> {
  data: T[];
  archive_library?: AsanaLibrary | null;
  current_page: number;
  last_page: number;
  total: number;
}
export interface Collection {
  id: string;
  name: string;
  description: string | null;
  revision: number;
  asana_ids: string[];
  items: Asana[];
  archived_at: string | null;
  items_count?: number;
  folder_id?: string | null;
  folder_path?: string | null;
}
export function errorText(error: unknown): string {
  if (error instanceof Error) return error.message;
  return 'Не удалось выполнить действие. Попробуйте ещё раз.';
}
export function categoryLabel(category: Category): string {
  return category.name;
}
export function asanaVariantLabel(card: Asana): string {
  switch (card.variant_source) {
    case 'source-sheet':
      return 'Из пяти листов';
    case 'reference':
      return 'Справочная карточка';
    default:
      return '';
  }
}
export function cardCount(count: number): string {
  const tail = Math.abs(count) % 100;
  const last = tail % 10;
  const word =
    tail >= 11 && tail <= 14
      ? 'карточек'
      : last === 1
        ? 'карточка'
        : last >= 2 && last <= 4
          ? 'карточки'
          : 'карточек';
  return `${count} ${word}`;
}
import type { DrawingDocument } from './drawing';
