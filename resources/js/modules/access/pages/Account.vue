<script setup lang="ts">
import PageHeading from '@/shared/PageHeading.vue';
import { onMounted, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { UserRound, CreditCard, Shield, Save, Send, Link2 } from '@lucide/vue';
import AppShell from '@/shared/AppShell.vue';
import { api } from '@/shared/api';
import { errorText } from '@/modules/catalog/types';
import { localDate, subscriptionStatuses, type Subscription } from '../types';
interface CatalogLinkData {
  mode: 'telegram' | 'website' | null;
  link: { id: number; partner: string } | null;
}
interface AccountData {
  user: {
    id: number;
    name: string;
    login: string;
    email: string | null;
    phone: string | null;
    telegram: string | null;
    requisites: string | null;
    avatar_url: string | null;
    is_admin: boolean;
  };
  workspace: { id: string; name: string; role: string };
  subscription: Subscription;
  own_asanas: number;
  plans: Record<string, { name: string; limits: Record<string, number | null> }>;
  telegram_login: { connected: boolean; password_enabled: boolean };
  catalog_link: CatalogLinkData;
}
const account = ref<AccountData | null>(null);
const error = ref(''),
  success = ref(''),
  loading = ref(true),
  busy = ref(false);
const form = useForm({
  name: '',
  login: '',
  email: '',
  phone: '',
  telegram: '',
  requisites: '',
  workspace_name: '',
  avatar: null as File | null,
  remove_avatar: false,
  profile_password: '',
});
const password = ref({ current_password: '', password: '', password_confirmation: '' });
const catalogCode = ref(''),
  issuedCode = ref(''),
  catalogBusy = ref(false),
  catalogError = ref(''),
  catalogStatus = ref('');
async function load() {
  loading.value = true;
  error.value = '';
  try {
    account.value = await api<AccountData>('/api/account');
    const { user, workspace } = account.value;
    form.defaults({
      name: user.name,
      login: user.login,
      email: user.email || '',
      phone: user.phone || '',
      telegram: user.telegram || '',
      requisites: user.requisites || '',
      workspace_name: workspace.name,
      avatar: null,
      remove_avatar: false,
      profile_password: '',
    });
    form.reset();
  } catch (failure) {
    error.value = errorText(failure);
  } finally {
    loading.value = false;
  }
}
function save() {
  success.value = '';
  form.post('/account/profile', {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      success.value = 'Профиль сохранён.';
      void load();
    },
  });
}
function selectAvatar(event: Event) {
  const input = event.target as HTMLInputElement;
  form.avatar = input.files?.[0] || null;
  if (form.avatar) form.remove_avatar = false;
}
async function updatePassword() {
  if (busy.value) return;
  error.value = success.value = '';
  busy.value = true;
  try {
    const result = await api<{ message: string }>('/api/account/password', {
      method: 'POST',
      body: JSON.stringify(password.value),
    });
    success.value = result.message;
    password.value = { current_password: '', password: '', password_confirmation: '' };
  } catch (failure) {
    error.value = errorText(failure);
  } finally {
    busy.value = false;
  }
}
async function cancelRenewal() {
  if (!account.value || busy.value) return;
  busy.value = true;
  try {
    account.value.subscription = await api<Subscription>('/api/account/subscription/cancel-renewal', {
      method: 'POST',
      body: JSON.stringify({ expected_revision: account.value.subscription.revision }),
    });
    success.value = 'Продление отменено. Доступ сохраняется до окончания периода.';
  } catch (failure) {
    error.value = errorText(failure);
  } finally {
    busy.value = false;
  }
}
async function updateCatalogLink(action: 'issue' | 'redeem' | 'revoke') {
  if (!account.value || catalogBusy.value) return;
  const path = '/api/account/catalog-link';
  const link = account.value.catalog_link.link;
  catalogError.value = catalogStatus.value = '';
  catalogBusy.value = true;
  try {
    if (action === 'issue') {
      const result = await api<{ code: string }>(`${path}/code`, { method: 'POST' });
      issuedCode.value = result.code;
    } else if (action === 'redeem') {
      account.value.catalog_link = await api<CatalogLinkData>(path, {
        method: 'POST',
        body: JSON.stringify({ code: catalogCode.value.trim() }),
      });
      catalogCode.value = '';
      catalogStatus.value = 'Личный каталог подключён.';
    } else if (link) {
      account.value.catalog_link = await api<CatalogLinkData>(`${path}/${link.id}`, { method: 'DELETE' });
      issuedCode.value = '';
      catalogStatus.value = 'Связь каталогов отключена.';
    }
  } catch (failure) {
    catalogError.value = errorText(failure);
  } finally {
    catalogBusy.value = false;
  }
}
async function copyCatalogCode() {
  catalogStatus.value = '';
  try {
    await navigator.clipboard.writeText(issuedCode.value);
    catalogStatus.value = 'Код скопирован.';
  } catch {
    catalogStatus.value = 'Выделите код и скопируйте его вручную.';
  }
}
onMounted(load);
</script>
<template>
  <Head title="Личный кабинет" />
  <AppShell section="account">
    <PageHeading
      eyebrow="Ваше пространство"
      title="Личный кабинет"
      description="Профиль, доступ и настройки вашего аккаунта."
    >
      <Link v-if="account?.user.is_admin" href="/admin" class="btn btn-secondary"
        ><Shield :size="17" />Администрирование</Link
      >
    </PageHeading>
    <div v-if="error" class="error-banner" role="alert">{{ error }}</div>
    <p v-if="success" class="success-banner" role="status">{{ success }}</p>
    <p v-if="loading" class="muted" role="status">Загружаем кабинет…</p>
    <div v-if="account" class="account-grid">
      <section class="card account-card">
        <h2><UserRound :size="20" />Профиль</h2>
        <form class="profile-form" @submit.prevent="save">
          <label
            v-for="field in ['name', 'login', 'email', 'phone', 'telegram'] as const"
            :key="field"
            class="field"
            ><span class="label">{{
              {
                name: 'Имя',
                login: 'Логин',
                email: 'Электронная почта',
                phone: 'Телефон',
                telegram: 'Telegram',
              }[field]
            }}</span
            ><input
              v-model="form[field]"
              class="input"
              :type="field === 'email' ? 'email' : field === 'phone' ? 'tel' : 'text'"
              :required="
                ['name', 'login'].includes(field) ||
                (field === 'email' && account.telegram_login.password_enabled)
              "
              :readonly="!account.telegram_login.password_enabled && ['login', 'email'].includes(field)"
              :maxlength="field === 'email' ? 255 : field === 'login' || field === 'phone' ? 64 : 120"
            /><span v-if="form.errors[field]" class="field-error">{{ form.errors[field] }}</span></label
          >
          <label
            v-if="
              account.telegram_login.password_enabled &&
              (form.login !== account.user.login || form.email !== (account.user.email || ''))
            "
            class="field"
          >
            <span class="label">Текущий пароль для изменения логина или почты</span>
            <input
              v-model="form.profile_password"
              class="input"
              type="password"
              autocomplete="current-password"
              required
            />
            <span v-if="form.errors.profile_password" class="field-error">{{
              form.errors.profile_password
            }}</span>
          </label>
          <label class="field"
            ><span class="label">Название пространства</span
            ><input
              v-model="form.workspace_name"
              class="input"
              maxlength="160"
              required
              :readonly="account.workspace.role !== 'owner'"
            /><span v-if="form.errors.workspace_name" class="field-error">{{
              form.errors.workspace_name
            }}</span></label
          >
          <label class="field"
            ><span class="label">Реквизиты — необязательно</span
            ><textarea v-model="form.requisites" class="textarea" rows="3" maxlength="3000" /><span
              v-if="form.errors.requisites"
              class="field-error"
              >{{ form.errors.requisites }}</span
            ></label
          >
          <div class="avatar-field">
            <img
              v-if="account.user.avatar_url && !form.remove_avatar"
              :src="account.user.avatar_url"
              alt="Ваш аватар"
            /><label class="field"
              ><span class="label">Аватар</span
              ><input type="file" accept="image/png,image/jpeg,image/webp" @change="selectAvatar" /><small
                class="muted"
                >PNG, JPEG или WebP · до 2 МБ и 4 мегапикселей.</small
              ><span v-if="form.errors.avatar" class="field-error">{{ form.errors.avatar }}</span></label
            >
          </div>
          <label v-if="account.user.avatar_url" class="check-label"
            ><input v-model="form.remove_avatar" type="checkbox" @change="form.avatar = null" />Убрать
            аватар</label
          >
          <button class="btn btn-primary" :disabled="form.processing">
            <Save :size="17" />{{ form.processing ? 'Сохраняем…' : 'Сохранить профиль' }}
          </button>
        </form>
      </section>
      <div class="account-column">
        <section v-if="account.catalog_link.mode" class="card account-card catalog-link-card">
          <h2><Link2 :size="20" />Личный каталог на сайте и в Telegram</h2>
          <template v-if="account.catalog_link.link">
            <p>
              {{ account.catalog_link.mode === 'telegram' ? 'Каталог сайта' : 'Кабинет Telegram' }}
              «{{ account.catalog_link.link.partner }}» подключён. Личные асаны обоих кабинетов доступны для
              редактирования в разделе «Мои» на сайте и в Mini App.
            </p>
            <button
              type="button"
              class="btn btn-secondary catalog-link-action"
              :disabled="catalogBusy"
              @click="updateCatalogLink('revoke')"
            >
              Отключить связь
            </button>
          </template>
          <template v-else-if="account.catalog_link.mode === 'telegram'">
            <p>Получите код и введите его в личном кабинете на сайте. Код действует 10 минут.</p>
            <button
              type="button"
              class="btn btn-secondary catalog-link-action"
              :disabled="catalogBusy"
              @click="updateCatalogLink('issue')"
            >
              {{ issuedCode ? 'Получить новый код' : 'Получить код' }}
            </button>
            <div v-if="issuedCode" class="catalog-code">
              <label class="field">
                <span class="label">Код подключения</span>
                <input class="input" :value="issuedCode" readonly />
              </label>
              <button type="button" class="btn btn-secondary" @click="copyCatalogCode">Скопировать</button>
            </div>
          </template>
          <template v-else>
            <p>
              Введите код из своего кабинета в Mini App. После подключения вы сможете редактировать личные
              асаны обоих кабинетов в разделе «Мои».
            </p>
            <form class="profile-form" @submit.prevent="updateCatalogLink('redeem')">
              <label class="field">
                <span class="label">Код из Mini App</span>
                <input
                  v-model.trim="catalogCode"
                  class="input"
                  autocomplete="off"
                  autocapitalize="none"
                  :spellcheck="false"
                  minlength="24"
                  maxlength="24"
                  required
                />
              </label>
              <button class="btn btn-secondary catalog-link-action" :disabled="catalogBusy">
                Подключить каталог
              </button>
            </form>
          </template>
          <p v-if="catalogError" class="field-error" role="alert">{{ catalogError }}</p>
          <p v-if="catalogStatus" class="muted" role="status">{{ catalogStatus }}</p>
        </section>
        <section v-if="account.telegram_login.connected" class="card account-card">
          <h2><Send :size="20" />Telegram</h2>
          <p>В Mini App вы автоматически входите в этот отдельный кабинет через свой Telegram.</p>
        </section>
        <section class="card account-card">
          <h2><CreditCard :size="20" />Подписка</h2>
          <h3>{{ account.subscription.plan_name }}</h3>
          <p>{{ subscriptionStatuses[account.subscription.status] || account.subscription.status }}</p>
          <p class="muted">
            {{
              account.subscription.ends_at
                ? `Доступ до ${localDate(account.subscription.ends_at)}`
                : localDate(null)
            }}
          </p>
          <dl class="limits">
            <div>
              <dt>Собственные асаны</dt>
              <dd>
                {{
                  account.subscription.limits.asanas == null
                    ? 'Без лимита'
                    : `${account.own_asanas} из ${account.subscription.limits.asanas}`
                }}
              </dd>
            </div>
            <div>
              <dt>Практики и шаблоны</dt>
              <dd>{{ account.subscription.limits.practices ?? 'Без лимита' }}</dd>
            </div>
            <div>
              <dt>Мезоциклы</dt>
              <dd>{{ account.subscription.limits.mesocycles === 0 ? 'Тариф «Про»' : 'Без лимита' }}</dd>
            </div>
          </dl>
          <p class="muted">Стартовая библиотека не расходует лимит собственных асан.</p>
          <p v-if="account.subscription.status === 'trialing'" class="muted">
            После пробного периода действует базовый тариф.
            {{ account.plans.basic?.limits.asanas }} собственных асан и
            {{ account.plans.basic?.limits.practices }} практик и шаблонов.
          </p>
          <p
            v-if="
              account.subscription.payment_provider_connected && account.subscription.cancel_at_period_end
            "
            class="muted"
          >
            Автопродление отключено.
          </p>
          <button
            v-else-if="account.subscription.payment_provider_connected && account.workspace.role === 'owner'"
            type="button"
            class="btn btn-secondary"
            :disabled="busy"
            @click="cancelRenewal"
          >
            Отменить продление
          </button>
          <h3 v-if="account.subscription.payments.length">История платежей</h3>
          <ul v-if="account.subscription.payments.length" class="payments">
            <li v-for="payment in account.subscription.payments" :key="payment.id">
              {{ (payment.amount_minor / 100).toLocaleString('ru-RU') }} {{ payment.currency }} ·
              {{ payment.status }} · {{ localDate(payment.paid_at) }}
            </li>
          </ul>
        </section>
        <section v-if="account.telegram_login.password_enabled" class="card account-card">
          <h2>Изменить пароль</h2>
          <form class="profile-form" @submit.prevent="updatePassword">
            <label class="field"
              ><span class="label">Текущий пароль</span
              ><input
                v-model="password.current_password"
                class="input"
                type="password"
                autocomplete="current-password"
                required /></label
            ><label class="field"
              ><span class="label">Новый пароль</span
              ><input
                v-model="password.password"
                class="input"
                type="password"
                autocomplete="new-password"
                minlength="8"
                required /></label
            ><label class="field"
              ><span class="label">Повторите новый пароль</span
              ><input
                v-model="password.password_confirmation"
                class="input"
                type="password"
                autocomplete="new-password"
                required /></label
            ><button class="btn btn-secondary" :disabled="busy">Сохранить пароль</button>
          </form>
        </section>
      </div>
    </div>
  </AppShell>
</template>
<style scoped>
.account-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 24px;
  margin-top: 24px;
  align-items: start;
}
.account-column {
  display: grid;
  gap: 24px;
}
.account-card {
  background: #fff;
  border: 1px solid var(--line);
  border-radius: var(--panel-radius);
  padding: var(--panel-padding);
  min-width: 0;
  box-shadow: var(--panel-shadow);
}
h2 {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 19px;
  margin: 0 0 20px;
  font-weight: 650;
  letter-spacing: -0.025em;
}
h3 {
  font-size: 16px;
  margin: 20px 0 10px;
  font-weight: 600;
}
p {
  font-size: 14px;
  line-height: 1.6;
}
.profile-form {
  display: grid;
  gap: 16px;
}
.catalog-link-card p {
  overflow-wrap: anywhere;
}
.catalog-link-action {
  justify-self: start;
}
.catalog-code {
  display: flex;
  align-items: end;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
}
.catalog-code .field {
  flex: 1 1 15rem;
  min-width: 0;
}
.catalog-code input {
  min-width: 0;
  width: 100%;
  font-family: monospace;
}
.avatar-field {
  display: flex;
  gap: 15px;
  align-items: center;
  min-width: 0;
}
.avatar-field img {
  width: 70px;
  height: 70px;
  object-fit: cover;
  border-radius: 50%;
}
.avatar-field .field {
  flex: 1;
  min-width: 0;
}
.avatar-field input {
  width: 100%;
  font-size: 0.82rem;
}
.limits {
  display: grid;
  gap: 10px;
  font-size: 0.86rem;
}
.limits > div {
  display: flex;
  justify-content: space-between;
  gap: 12px;
}
dd {
  margin: 0;
  font-weight: 600;
}
.payments {
  padding-left: 16px;
  font-size: 0.83rem;
}
@media (max-width: 850px) {
  .account-grid {
    grid-template-columns: 1fr;
  }
}
@media (max-width: 480px) {
  .account-card {
    padding: var(--panel-padding);
  }
}
</style>
