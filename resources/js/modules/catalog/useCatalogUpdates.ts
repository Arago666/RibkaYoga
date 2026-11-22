import { onBeforeUnmount, onMounted, ref } from 'vue';
import { api } from '@/shared/api';

interface CatalogContext {
  common_enabled: boolean;
  can_edit_common: boolean;
  personal_workspace_id: string | null;
  version: string;
}

export function useCatalogUpdates(refresh: () => void, enabled: () => boolean = () => true) {
  const context = ref<CatalogContext>();
  let timer: ReturnType<typeof setInterval> | undefined;
  let pending = false;
  let active = true;

  async function check() {
    if (pending || document.hidden || !enabled()) return;
    try {
      pending = true;
      const latest = await api<CatalogContext>('/api/asanas/catalog-context', { cache: 'no-store' });
      if (!active || !enabled()) return;
      const previous = context.value;
      context.value = latest;
      if (previous?.version !== latest.version || previous?.common_enabled !== latest.common_enabled)
        refresh();
    } catch {
      // The existing catalogue stays available while background refresh is offline.
    } finally {
      pending = false;
    }
  }

  onMounted(() => {
    void check();
    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', check);
    timer = setInterval(check, 3000);
  });
  onBeforeUnmount(() => {
    active = false;
    window.removeEventListener('focus', check);
    document.removeEventListener('visibilitychange', check);
    clearInterval(timer);
  });

  return context;
}
