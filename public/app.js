/* Yggdrasil 控制台前端（Vue 3 + Element Plus + Vue Router）
 * 单页应用：安装向导 / 邮箱验证 / 微软回调 均已合并为 SPA 路由。
 */
const API_BASE = window.location.origin;

const api = axios.create({ baseURL: API_BASE });

/* ------------------------------------------------------------------ */
/* 全局状态                                                            */
/* ------------------------------------------------------------------ */
const SETTINGS_DEFAULTS = {
  DB_HOST: '', DB_PORT: '3306', DB_NAME: 'yggdrasil', DB_USER: 'root', DB_PASS: '', DB_CONNECT_TIMEOUT: '10',
  BASE_URL: '', STORAGE_DRIVER: 'local', LOCAL_STORAGE_PATH: '',
  S3_ENDPOINT: '', S3_REGION: 'us-east-1', S3_BUCKET: '', S3_ACCESS_KEY: '', S3_SECRET_KEY: '', S3_PREFIX: 'textures', S3_PATH_STYLE: '1',
  CLOUDREVE_WEBDAV_URL: '', CLOUDREVE_WEBDAV_USER: '', CLOUDREVE_WEBDAV_PASS: '',
  ONEDRIVE_WEBDAV_URL: '', ONEDRIVE_WEBDAV_USER: '', ONEDRIVE_WEBDAV_PASS: '',
  MS_CLIENT_ID: '', MS_CLIENT_SECRET: '', MS_REDIRECT_URI: '', MS_TENANT: 'consumers',
  MAIL_FROM: '', REQUIRE_EMAIL_VERIFICATION: '1',
  SMTP_HOST: '', SMTP_PORT: '587', SMTP_USER: '', SMTP_PASS: '', SMTP_SECURE: 'tls',
  BLOCKED_SERVERS: '',
};

const store = Vue.reactive({
  installed: null,
  envChecks: [],
  user: null,
  profiles: [],
  oauthProviders: [],
  oauthProvidersAdmin: [],
  loading: false,
  settingsForm: { ...SETTINGS_DEFAULTS },
  secretsSet: [],
});

let loadingCount = 0;
const syncLoading = () => { store.loading = loadingCount > 0; };

api.interceptors.request.use((c) => { loadingCount++; syncLoading(); return c; });
api.interceptors.response.use(
  (r) => { loadingCount = Math.max(loadingCount - 1, 0); syncLoading(); return r; },
  (err) => {
    loadingCount = Math.max(loadingCount - 1, 0);
    syncLoading();
    // 401 多来自会话初始化，避免打扰用户
    if (err?.response?.status !== 401) {
      const msg = err?.response?.data?.error || err?.response?.data?.message || err?.message || '请求失败';
      ElementPlus.ElMessage.error(msg);
    }
    return Promise.reject(err);
  }
);

const setToken = (token) => {
  localStorage.setItem('accessToken', token);
  api.defaults.headers.common.Authorization = `Bearer ${token}`;
};
const clearToken = () => {
  localStorage.removeItem('accessToken');
  delete api.defaults.headers.common.Authorization;
};

async function loadMe() {
  store.user = (await api.get('/api/me')).data;
  if (store.user.role === 'admin') {
    await Promise.all([loadOAuthProvidersAdmin(), loadSettings()]);
  }
}
async function loadProfiles() { store.profiles = (await api.get('/api/profiles')).data.profiles || []; }
async function loadOAuthProviders() { store.oauthProviders = (await api.get('/oauth/providers')).data.providers || []; }
async function loadOAuthProvidersAdmin() { store.oauthProvidersAdmin = (await api.get('/api/admin/oauth-providers')).data.providers || []; }
async function loadSettings() {
  const data = (await api.get('/api/admin/settings')).data;
  const settings = data.settings || {};
  store.settingsForm = { ...SETTINGS_DEFAULTS, ...settings };
  store.secretsSet = data.secrets_set || [];
}
async function initSession() {
  // 先判断是否已安装；未安装时直接进入安装向导，不请求业务接口
  try {
    const status = (await api.get('/api/install/status')).data;
    store.installed = !!status.installed;
    store.envChecks = status.checks || [];
  } catch {
    store.installed = true; // 状态未知时按已安装处理，避免误入安装页
  }
  if (!store.installed) return;

  const token = localStorage.getItem('accessToken');
  if (token) {
    api.defaults.headers.common.Authorization = `Bearer ${token}`;
    try { await loadMe(); } catch { clearToken(); }
  }
  try { await loadOAuthProviders(); } catch { /* ignore */ }
}

const authHeaders = () => (api.defaults.headers.common.Authorization
  ? { Authorization: api.defaults.headers.common.Authorization } : {});

/* ------------------------------------------------------------------ */
/* 视图                                                                */
/* ------------------------------------------------------------------ */
const LoginView = {
  template: `
    <el-container class="page">
      <el-header class="header"><div class="title">MCSOG Skin Server</div></el-header>
      <el-main>
        <el-card class="block">
          <el-form label-position="top">
            <el-form-item label="用户名或邮箱"><el-input v-model="form.username" /></el-form-item>
            <el-form-item label="密码"><el-input v-model="form.password" type="password" @keyup.enter="login" /></el-form-item>
            <el-space>
              <el-button type="primary" @click="login">登录</el-button>
              <el-button @click="$router.push('/register')">去注册</el-button>
              <el-button type="warning" plain @click="resend">重发验证邮件</el-button>
            </el-space>
          </el-form>
          <el-divider />
          <div class="section-title">OAuth 登录</div>
          <el-space wrap>
            <el-button v-for="p in store.oauthProviders" :key="p.key" @click="oauth(p.key)">{{ p.name }}</el-button>
            <span v-if="!store.oauthProviders.length" class="muted">未配置</span>
          </el-space>
        </el-card>
      </el-main>
    </el-container>`,
  data: () => ({ form: { username: '', password: '' }, store }),
  methods: {
    async login() {
      const { data } = await api.post('/api/login', this.form);
      setToken(data.accessToken);
      store.user = data.user;
      await loadProfiles();
      if (data.user.role === 'admin') await Promise.all([loadOAuthProvidersAdmin(), loadSettings()]);
      this.$router.push('/dashboard/profiles');
    },
    async resend() {
      try {
        const { value } = await ElementPlus.ElMessageBox.prompt('请输入注册邮箱', '重发验证邮件', { confirmButtonText: '发送', cancelButtonText: '取消' });
        await api.post('/api/resend-verification', { email: value });
        ElementPlus.ElMessage.success('已发送，请查收邮箱');
      } catch { /* cancelled */ }
    },
    oauth(provider) { window.location.href = `${API_BASE}/oauth/${provider}/redirect`; },
  },
};

const RegisterView = {
  template: `
    <el-container class="page">
      <el-header class="header"><div class="title">注册</div></el-header>
      <el-main>
        <el-card class="block">
          <el-form label-position="top">
            <el-form-item label="用户名"><el-input v-model="form.username" /></el-form-item>
            <el-form-item label="邮箱"><el-input v-model="form.email" /></el-form-item>
            <el-form-item label="密码"><el-input v-model="form.password" type="password" /></el-form-item>
            <el-space>
              <el-button type="success" @click="register">注册</el-button>
              <el-button @click="$router.push('/login')">去登录</el-button>
            </el-space>
          </el-form>
        </el-card>
      </el-main>
    </el-container>`,
  data: () => ({ form: { username: '', email: '', password: '' } }),
  methods: {
    async register() {
      const { data } = await api.post('/api/register', this.form);
      ElementPlus.ElMessage.success(data.requires_email_verification ? '注册成功，请查收邮箱完成验证' : '注册成功，请登录');
      this.$router.push('/login');
    },
  },
};

const DashboardLayout = {
  template: `
    <el-container class="page">
      <el-header class="header">
        <div class="title">MCSOG Skin Server</div>
        <el-space>
          <span class="muted">{{ store.user && store.user.username }}</span>
          <el-button type="danger" plain @click="logout">退出</el-button>
        </el-space>
      </el-header>
      <el-container>
        <el-aside width="220px">
          <el-menu router :default-active="$route.path">
            <el-menu-item index="/dashboard/profiles">角色与皮肤</el-menu-item>
            <el-menu-item index="/dashboard/official">正版验证</el-menu-item>
            <el-menu-item index="/dashboard/integration">启动器接入</el-menu-item>
            <el-menu-item index="/dashboard/oauth-management">第三方账号</el-menu-item>
            <el-menu-item v-if="isAdmin" index="/dashboard/users">用户管理</el-menu-item>
            <el-menu-item v-if="isAdmin" index="/dashboard/oauth">OAuth 配置</el-menu-item>
            <el-menu-item v-if="isAdmin" index="/dashboard/settings">系统配置</el-menu-item>
          </el-menu>
        </el-aside>
        <el-main><router-view /></el-main>
      </el-container>
    </el-container>`,
  data: () => ({ store }),
  computed: { isAdmin() { return store.user && store.user.role === 'admin'; } },
  methods: {
    async logout() {
      try { await api.post('/api/logout'); } catch { /* ignore */ }
      clearToken();
      store.user = null;
      store.profiles = [];
      this.$router.push('/login');
    },
  },
};

const ProfilesView = {
  template: `
    <el-card class="block">
      <template #header>创建角色</template>
      <el-input v-model="newName" placeholder="角色名（3-16 位字母数字下划线）" />
      <el-button type="primary" class="mt-12" @click="create">创建</el-button>
    </el-card>
    <el-card class="block">
      <template #header>角色列表</template>
      <div v-if="!store.profiles.length" class="muted">暂无角色</div>
      <div v-for="p in store.profiles" :key="p.uuid" class="profile-item">
        <div class="profile-name">{{ p.name }}</div>
        <el-input v-model="p.skin_url" placeholder="皮肤 URL" />
        <el-input v-model="p.cape_url" placeholder="披风 URL" class="mt-8" />
        <el-space wrap class="mt-8">
          <el-upload :action="API_BASE + '/api/profiles/' + p.uuid + '/skin'" :headers="authHeaders()"
            :show-file-list="false" name="file" :before-upload="beforeUpload"
            :on-success="(r) => onUpload(p, r, 'skin_url')" :on-error="onError">
            <el-button type="primary">上传皮肤</el-button>
          </el-upload>
          <el-button type="danger" plain @click="delTexture(p, 'skin')">删除皮肤</el-button>
          <el-upload :action="API_BASE + '/api/profiles/' + p.uuid + '/cape'" :headers="authHeaders()"
            :show-file-list="false" name="file" :before-upload="beforeUpload"
            :on-success="(r) => onUpload(p, r, 'cape_url')" :on-error="onError">
            <el-button type="primary">上传披风</el-button>
          </el-upload>
          <el-button type="danger" plain @click="delTexture(p, 'cape')">删除披风</el-button>
        </el-space>
        <el-space wrap class="mt-8">
          <el-button type="success" plain @click="save(p)">保存</el-button>
          <el-button type="danger" plain @click="remove(p)">删除</el-button>
        </el-space>
      </div>
    </el-card>`,
  data: () => ({ store, newName: '', API_BASE, authHeaders }),
  async created() { if (store.user) await loadProfiles(); },
  methods: {
    async create() {
      if (!this.newName) return;
      await api.post('/api/profiles', { name: this.newName });
      this.newName = '';
      await loadProfiles();
    },
    async save(p) { await api.put(`/api/profiles/${p.uuid}`, { skin_url: p.skin_url, cape_url: p.cape_url }); ElementPlus.ElMessage.success('已保存'); },
    async remove(p) {
      await ElementPlus.ElMessageBox.confirm('确定删除该角色？', '提示', { type: 'warning' });
      await api.delete(`/api/profiles/${p.uuid}`);
      await loadProfiles();
    },
    beforeUpload(file) {
      if (file.type !== 'image/png') { ElementPlus.ElMessage.error('仅支持 PNG 文件'); return false; }
      if (file.size > 5 * 1024 * 1024) { ElementPlus.ElMessage.error('文件过大（最大 5MB）'); return false; }
      return true;
    },
    onUpload(p, res, field) { if (res && res.url) { p[field] = res.url; ElementPlus.ElMessage.success('上传成功'); } },
    onError() { ElementPlus.ElMessage.error('上传失败'); },
    async delTexture(p, type) {
      await ElementPlus.ElMessageBox.confirm(`确定删除${type === 'skin' ? '皮肤' : '披风'}？`, '提示', { type: 'warning' });
      await api.delete(`/api/profiles/${p.uuid}/${type}`);
      p[type === 'skin' ? 'skin_url' : 'cape_url'] = '';
    },
  },
};

const OfficialView = {
  template: `
    <el-card class="block">
      <template #header>正版验证</template>
      <div class="muted">使用微软账号验证，可自动同步官方角色名、UUID、皮肤与披风。</div>
      <el-button type="primary" class="mt-12" @click="start">使用微软账号验证并同步</el-button>
    </el-card>`,
  methods: {
    async start() {
      const { data } = await api.get('/api/official/ms/auth-url');
      if (data.url) window.location.href = data.url;
    },
  },
};

const IntegrationView = {
  template: `
    <el-card class="block">
      <template #header>启动器接入</template>
      <div class="muted">拖拽按钮到 HMCL / PCL 启动器的第三方登录区域，或手动复制下方地址。</div>
      <el-space class="mt-12">
        <a class="drag-link" :href="dragUri" draggable="true" @dragstart="onDrag">
          <el-button type="primary">拖拽添加第三方登录</el-button>
        </a>
        <el-button @click="copy">复制接入链接</el-button>
      </el-space>
      <el-input class="mt-12" :model-value="dragUri" readonly />
      <div class="mt-12 muted">API 地址：{{ apiRoot }}</div>
    </el-card>`,
  data() {
    const apiRoot = API_BASE + '/yggdrasil';
    return { apiRoot, dragUri: `authlib-injector:yggdrasil-server:${encodeURIComponent(apiRoot)}` };
  },
  methods: {
    onDrag(e) { e.dataTransfer.effectAllowed = 'copy'; e.dataTransfer.setData('text/plain', this.dragUri); e.dataTransfer.setData('text/uri-list', this.dragUri); },
    async copy() { try { await navigator.clipboard.writeText(this.dragUri); ElementPlus.ElMessage.success('已复制'); } catch { /* ignore */ } },
  },
};

const OAuthManagementView = {
  template: `
    <el-card class="block">
      <template #header>第三方账号管理</template>
      <div v-if="!providers.length" class="muted">暂无可用的 OAuth 提供商</div>
      <div v-for="p in providers" :key="p.key" class="oauth-item">
        <div class="oauth-name">{{ p.name }}</div>
        <el-space>
          <el-tag :type="p.isBound ? 'success' : 'info'">{{ p.isBound ? '已绑定' : '未绑定' }}</el-tag>
          <el-button v-if="!p.isBound" type="primary" @click="bind(p)">绑定</el-button>
          <el-button v-else type="danger" plain @click="unbind(p)">解绑</el-button>
        </el-space>
      </div>
    </el-card>`,
  data: () => ({ providers: [] }),
  async created() { await this.load(); },
  methods: {
    async load() { this.providers = (await api.get('/oauth/listProviders')).data.providers || []; },
    async bind(p) {
      const { data } = await api.post(`/oauth/${p.key}/bind-url`);
      if (data.url) window.location.href = data.url;
    },
    async unbind(p) { await api.post(`/oauth/${p.key}/unbind`); ElementPlus.ElMessage.success('解绑成功'); await this.load(); },
  },
};

const OAuthBindView = {
  template: `
    <el-container class="page">
      <el-header class="header"><div class="title">绑定第三方账号</div></el-header>
      <el-main>
        <el-card class="block">
          <el-alert type="info" :closable="false" show-icon :title="'来源：' + provider" />
          <el-tabs v-model="tab" class="mt-12">
            <el-tab-pane label="注册新账号" name="register">
              <el-form label-position="top">
                <el-form-item label="用户名"><el-input v-model="reg.username" /></el-form-item>
                <el-form-item label="邮箱"><el-input v-model="reg.email" /></el-form-item>
                <el-form-item label="密码"><el-input v-model="reg.password" type="password" /></el-form-item>
                <el-button type="success" @click="confirm('register')">注册并绑定</el-button>
              </el-form>
            </el-tab-pane>
            <el-tab-pane label="绑定已有账号" name="login">
              <el-form label-position="top">
                <el-form-item label="用户名或邮箱"><el-input v-model="login.username" /></el-form-item>
                <el-form-item label="密码"><el-input v-model="login.password" type="password" /></el-form-item>
                <el-button type="primary" @click="confirm('login')">登录并绑定</el-button>
              </el-form>
            </el-tab-pane>
          </el-tabs>
        </el-card>
      </el-main>
    </el-container>`,
  data: () => ({ provider: '', pending: '', tab: 'register', reg: { username: '', email: '', password: '' }, login: { username: '', password: '' } }),
  created() {
    this.pending = this.$route.query.pending;
    this.provider = this.$route.query.provider || '未知';
    if (!this.pending) this.$router.push('/login');
  },
  methods: {
    async confirm(action) {
      const payload = { pending_token: this.pending, action, ...(action === 'register' ? this.reg : this.login) };
      const { data } = await api.post('/oauth/confirm', payload);
      if (data.requires_email_verification) {
        ElementPlus.ElMessage.success('注册并绑定成功，请查收邮箱完成验证后再登录');
        this.$router.push('/login');
        return;
      }
      setToken(data.accessToken);
      await loadMe();
      ElementPlus.ElMessage.success('绑定成功');
      this.$router.push('/dashboard/profiles');
    },
  },
};

const AuthCallbackView = {
  template: '<div class="center-msg">正在处理…</div>',
  async created() {
    const q = this.$route.query;
    if (q.code) {
      try {
        const { data } = await api.post('/oauth/exchange', { code: q.code });
        setToken(data.accessToken);
        await loadMe();
        this.$router.push('/dashboard/profiles');
      } catch {
        this.$router.push('/login');
      }
    } else if (q.error) {
      ElementPlus.ElMessage.error(q.error);
      this.$router.push('/login');
    } else if (q.message) {
      ElementPlus.ElMessage.success(q.message);
      this.$router.push('/dashboard/profiles');
    } else {
      this.$router.push('/login');
    }
  },
};

const UsersAdminView = {
  template: `
    <el-card class="block">
      <template #header>用户管理</template>
      <el-button @click="load">刷新</el-button>
      <el-table :data="users" style="width:100%" class="mt-12">
        <el-table-column prop="id" label="ID" width="70" />
        <el-table-column prop="username" label="用户名" />
        <el-table-column prop="email" label="邮箱" />
        <el-table-column prop="role" label="角色" width="90" />
        <el-table-column label="状态" width="170">
          <template #default="{ row }">
            <el-tag :type="row.is_disabled ? 'danger' : 'success'">{{ row.is_disabled ? '禁用' : '正常' }}</el-tag>
            <el-tag :type="row.is_email_verified ? 'success' : 'info'" style="margin-left:6px">{{ row.is_email_verified ? '已验证' : '未验证' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="360">
          <template #default="{ row }">
            <el-button size="small" type="primary" @click="openEdit(row)">编辑</el-button>
            <el-button size="small" type="danger" @click="remove(row)">删除</el-button>
            <el-button size="small" :type="row.is_disabled ? 'success' : 'warning'" @click="toggle(row)">{{ row.is_disabled ? '启用' : '禁用' }}</el-button>
            <el-button size="small" type="info" @click="toggleRole(row)">{{ row.role === 'admin' ? '取消管理员' : '设为管理员' }}</el-button>
          </template>
        </el-table-column>
      </el-table>

      <el-dialog v-model="editVisible" title="编辑用户" width="420px">
        <el-form label-width="90px">
          <el-form-item label="用户名"><el-input v-model="editForm.username" /></el-form-item>
          <el-form-item label="邮箱"><el-input v-model="editForm.email" /></el-form-item>
          <el-form-item label="角色">
            <el-select v-model="editForm.role">
              <el-option label="用户" value="user" /><el-option label="管理员" value="admin" />
            </el-select>
          </el-form-item>
          <el-form-item label="邮箱验证"><el-switch v-model="editForm.is_email_verified" /></el-form-item>
        </el-form>
        <template #footer>
          <el-button @click="editVisible = false">取消</el-button>
          <el-button type="primary" @click="saveEdit">保存</el-button>
        </template>
      </el-dialog>
    </el-card>`,
  data: () => ({ users: [], editVisible: false, editForm: { id: null, username: '', email: '', role: 'user', is_email_verified: false } }),
  async created() { await this.load(); },
  methods: {
    async load() { this.users = (await api.get('/api/admin/users')).data.users || []; },
    openEdit(u) { this.editForm = { ...u, is_email_verified: !!u.is_email_verified }; this.editVisible = true; },
    async saveEdit() {
      const { id, username, email, role, is_email_verified } = this.editForm;
      await api.put(`/api/admin/users/${id}`, { username, email, role });
      await api.put(`/api/admin/users/${id}/verify-email`, { is_verified: !!is_email_verified });
      this.editVisible = false;
      await this.load();
      ElementPlus.ElMessage.success('用户已更新');
    },
    async remove(u) {
      await ElementPlus.ElMessageBox.confirm('确定删除该用户？', '确认', { type: 'warning' });
      await api.delete(`/api/admin/users/${u.id}`);
      await this.load();
    },
    async toggle(u) { await api.post(`/api/admin/users/${u.id}/${u.is_disabled ? 'enable' : 'disable'}`); await this.load(); },
    async toggleRole(u) { await api.post(`/api/admin/users/${u.id}/${u.role === 'admin' ? 'demote' : 'promote'}`); await this.load(); },
  },
};

const emptyOAuthForm = () => ({ id: null, key: '', name: '', authorize_url: '', token_url: '', user_url: '', client_id: '', client_secret: '', scope: '', enabled: true });

const OAuthAdminView = {
  template: `
    <el-card class="block">
      <template #header>OAuth 提供商配置</template>
      <el-row :gutter="16">
        <el-col :span="12">
          <el-form label-position="top">
            <el-form-item label="key"><el-input v-model="form.key" placeholder="如 github" /></el-form-item>
            <el-form-item label="显示名称"><el-input v-model="form.name" /></el-form-item>
            <el-form-item label="authorize_url"><el-input v-model="form.authorize_url" /></el-form-item>
            <el-form-item label="token_url"><el-input v-model="form.token_url" /></el-form-item>
            <el-form-item label="user_url"><el-input v-model="form.user_url" /></el-form-item>
            <el-form-item label="client_id"><el-input v-model="form.client_id" /></el-form-item>
            <el-form-item label="client_secret">
              <el-input v-model="form.client_secret" type="password" show-password :placeholder="form.id && form.has_client_secret ? '已配置，留空保持不变' : ''" />
            </el-form-item>
            <el-form-item label="scope"><el-input v-model="form.scope" /></el-form-item>
            <el-form-item label="启用"><el-switch v-model="form.enabled" /></el-form-item>
            <el-space>
              <el-button type="primary" @click="save">{{ form.id ? '更新' : '新增' }}</el-button>
              <el-button @click="reset">清空</el-button>
            </el-space>
          </el-form>
        </el-col>
        <el-col :span="12">
          <el-button @click="load">刷新</el-button>
          <div v-for="p in store.oauthProvidersAdmin" :key="p.id" class="oauth-item">
            <div class="oauth-name">{{ p.key }} <span class="muted">{{ p.name }}</span></div>
            <el-space>
              <el-tag :type="p.enabled ? 'success' : 'danger'">{{ p.enabled ? '启用' : '禁用' }}</el-tag>
              <el-button size="small" type="primary" plain @click="edit(p)">编辑</el-button>
              <el-button size="small" type="danger" plain @click="remove(p)">删除</el-button>
            </el-space>
          </div>
        </el-col>
      </el-row>
    </el-card>`,
  data: () => ({ store, form: emptyOAuthForm() }),
  methods: {
    async load() { await loadOAuthProvidersAdmin(); },
    edit(p) { this.form = { ...p, enabled: !!p.enabled }; },
    reset() { this.form = emptyOAuthForm(); },
    async save() {
      const payload = { ...this.form };
      if (payload.id) await api.put(`/api/admin/oauth-providers/${payload.id}`, payload);
      else await api.post('/api/admin/oauth-providers', payload);
      this.reset();
      await Promise.all([loadOAuthProvidersAdmin(), loadOAuthProviders()]);
      ElementPlus.ElMessage.success('已保存');
    },
    async remove(p) {
      await api.delete(`/api/admin/oauth-providers/${p.id}`);
      await Promise.all([loadOAuthProvidersAdmin(), loadOAuthProviders()]);
    },
  },
};

const SettingsAdminView = {
  template: `
    <el-card class="block">
      <template #header>系统配置</template>
      <el-row :gutter="16">
        <el-col :span="8">
          <div class="section-title">基础与存储</div>
          <el-form label-position="top">
            <el-form-item label="BASE_URL (.env)"><el-input v-model="store.settingsForm.BASE_URL" /></el-form-item>
            <el-form-item label="STORAGE_DRIVER"><el-input v-model="store.settingsForm.STORAGE_DRIVER" placeholder="local/s3/cloudreve/onedrive" /></el-form-item>
            <el-form-item label="LOCAL_STORAGE_PATH"><el-input v-model="store.settingsForm.LOCAL_STORAGE_PATH" /></el-form-item>
            <el-divider />
            <div class="section-title">S3 对象存储</div>
            <el-form-item label="S3_ENDPOINT"><el-input v-model="store.settingsForm.S3_ENDPOINT" placeholder="https://s3.us-east-1.amazonaws.com" /></el-form-item>
            <el-form-item label="S3_REGION"><el-input v-model="store.settingsForm.S3_REGION" placeholder="us-east-1 / auto" /></el-form-item>
            <el-form-item label="S3_BUCKET"><el-input v-model="store.settingsForm.S3_BUCKET" /></el-form-item>
            <el-form-item label="S3_ACCESS_KEY"><el-input v-model="store.settingsForm.S3_ACCESS_KEY" /></el-form-item>
            <el-form-item label="S3_SECRET_KEY">
              <el-input v-model="store.settingsForm.S3_SECRET_KEY" type="password" show-password :placeholder="secretHint('S3_SECRET_KEY')" />
            </el-form-item>
            <el-form-item label="S3_PREFIX"><el-input v-model="store.settingsForm.S3_PREFIX" placeholder="textures" /></el-form-item>
            <el-form-item label="S3_PATH_STYLE">
              <el-switch v-model="store.settingsForm.S3_PATH_STYLE" active-value="1" inactive-value="0" />
            </el-form-item>
            <el-divider />
            <div class="section-title">WebDAV 存储</div>
            <el-form-item label="CLOUDREVE_WEBDAV_URL"><el-input v-model="store.settingsForm.CLOUDREVE_WEBDAV_URL" /></el-form-item>
            <el-form-item label="CLOUDREVE_WEBDAV_USER"><el-input v-model="store.settingsForm.CLOUDREVE_WEBDAV_USER" /></el-form-item>
            <el-form-item label="CLOUDREVE_WEBDAV_PASS">
              <el-input v-model="store.settingsForm.CLOUDREVE_WEBDAV_PASS" type="password" show-password :placeholder="secretHint('CLOUDREVE_WEBDAV_PASS')" />
            </el-form-item>
            <el-form-item label="ONEDRIVE_WEBDAV_URL"><el-input v-model="store.settingsForm.ONEDRIVE_WEBDAV_URL" /></el-form-item>
            <el-form-item label="ONEDRIVE_WEBDAV_USER"><el-input v-model="store.settingsForm.ONEDRIVE_WEBDAV_USER" /></el-form-item>
            <el-form-item label="ONEDRIVE_WEBDAV_PASS">
              <el-input v-model="store.settingsForm.ONEDRIVE_WEBDAV_PASS" type="password" show-password :placeholder="secretHint('ONEDRIVE_WEBDAV_PASS')" />
            </el-form-item>
          </el-form>
        </el-col>
        <el-col :span="8">
          <div class="section-title">数据库 (.env)</div>
          <el-form label-position="top">
            <el-form-item label="DB_HOST"><el-input v-model="store.settingsForm.DB_HOST" /></el-form-item>
            <el-form-item label="DB_PORT"><el-input v-model="store.settingsForm.DB_PORT" /></el-form-item>
            <el-form-item label="DB_NAME"><el-input v-model="store.settingsForm.DB_NAME" /></el-form-item>
            <el-form-item label="DB_USER"><el-input v-model="store.settingsForm.DB_USER" /></el-form-item>
            <el-form-item label="DB_PASS">
              <el-input v-model="store.settingsForm.DB_PASS" type="password" show-password :placeholder="secretHint('DB_PASS')" />
            </el-form-item>
            <el-form-item label="DB_CONNECT_TIMEOUT"><el-input v-model="store.settingsForm.DB_CONNECT_TIMEOUT" /></el-form-item>
          </el-form>
        </el-col>
        <el-col :span="8">
          <div class="section-title">邮箱 / 正版</div>
          <el-form label-position="top">
            <el-form-item label="MAIL_FROM"><el-input v-model="store.settingsForm.MAIL_FROM" /></el-form-item>
            <el-form-item label="REQUIRE_EMAIL_VERIFICATION">
              <el-switch v-model="store.settingsForm.REQUIRE_EMAIL_VERIFICATION" active-value="1" inactive-value="0" />
            </el-form-item>
            <el-form-item label="SMTP_HOST"><el-input v-model="store.settingsForm.SMTP_HOST" /></el-form-item>
            <el-form-item label="SMTP_PORT"><el-input v-model="store.settingsForm.SMTP_PORT" /></el-form-item>
            <el-form-item label="SMTP_USER"><el-input v-model="store.settingsForm.SMTP_USER" /></el-form-item>
            <el-form-item label="SMTP_PASS">
              <el-input v-model="store.settingsForm.SMTP_PASS" type="password" show-password :placeholder="secretHint('SMTP_PASS')" />
            </el-form-item>
            <el-form-item label="SMTP_SECURE"><el-input v-model="store.settingsForm.SMTP_SECURE" placeholder="tls/ssl" /></el-form-item>
            <el-form-item label="MS_CLIENT_ID"><el-input v-model="store.settingsForm.MS_CLIENT_ID" /></el-form-item>
            <el-form-item label="MS_CLIENT_SECRET">
              <el-input v-model="store.settingsForm.MS_CLIENT_SECRET" type="password" show-password :placeholder="secretHint('MS_CLIENT_SECRET')" />
            </el-form-item>
            <el-form-item label="MS_REDIRECT_URI"><el-input v-model="store.settingsForm.MS_REDIRECT_URI" /></el-form-item>
            <el-form-item label="MS_TENANT"><el-input v-model="store.settingsForm.MS_TENANT" /></el-form-item>
          </el-form>
        </el-col>
      </el-row>

      <el-divider />

      <div class="section-title">会话服务器</div>
      <el-form label-position="top">
        <el-form-item label="BLOCKED_SERVERS">
          <el-input type="textarea" :rows="6" v-model="store.settingsForm.BLOCKED_SERVERS" placeholder="每行一个服务器主机名或 IP" />
        </el-form-item>
      </el-form>

      <el-space class="mt-12">
        <el-button type="primary" @click="save">保存配置</el-button>
        <el-button @click="refresh">刷新</el-button>
      </el-space>
    </el-card>`,
  data: () => ({ store }),
  async created() { await loadSettings(); },
  methods: {
    secretHint(key) { return store.secretsSet.includes(key) ? '已配置，留空保持不变' : ''; },
    async save() { await api.put('/api/admin/settings', store.settingsForm); await loadSettings(); ElementPlus.ElMessage.success('已保存'); },
    async refresh() { await loadSettings(); ElementPlus.ElMessage.success('已刷新'); },
  },
};

const InstallView = {
  template: `
    <el-container class="page">
      <el-header class="header"><div class="title">MCSOG Skin Server 安装向导</div></el-header>
      <el-main>
        <el-card v-if="store.envChecks.length" class="block">
          <template #header>环境检查</template>
          <el-space wrap>
            <el-tag v-for="c in store.envChecks" :key="c.name" :type="c.ok ? 'success' : (c.required ? 'danger' : 'warning')">
              {{ c.name }}：{{ c.ok ? '通过' : '未满足' }}（{{ c.detail }}）
            </el-tag>
          </el-space>
          <el-alert v-if="hasBlockingError" class="mt-12" type="error" :closable="false" show-icon
            title="存在未满足的必需运行条件，请先在服务器修复后再执行安装。" />
        </el-card>
        <el-card class="block">
          <el-form label-position="top">
            <el-row :gutter="16">
              <el-col :span="12">
                <div class="section-title">管理员</div>
                <el-form-item label="用户名"><el-input v-model="form.username" /></el-form-item>
                <el-form-item label="邮箱"><el-input v-model="form.email" /></el-form-item>
                <el-form-item label="密码"><el-input v-model="form.password" type="password" /></el-form-item>
                <div class="section-title mt-12">站点</div>
                <el-form-item label="站点地址"><el-input v-model="form.base_url" placeholder="http://localhost:8000" /></el-form-item>
              </el-col>
              <el-col :span="12">
                <div class="section-title">数据库</div>
                <el-form-item label="DB_HOST"><el-input v-model="form.db_host" /></el-form-item>
                <el-form-item label="DB_PORT"><el-input v-model="form.db_port" /></el-form-item>
                <el-form-item label="DB_NAME"><el-input v-model="form.db_name" /></el-form-item>
                <el-form-item label="DB_USER"><el-input v-model="form.db_user" /></el-form-item>
                <el-form-item label="DB_PASS"><el-input v-model="form.db_pass" type="password" /></el-form-item>
                <el-button @click="testDb">测试连接</el-button>
              </el-col>
            </el-row>
            <el-divider />
            <div class="section-title">邮箱配置（可选）</div>
            <el-row :gutter="16">
              <el-col :span="12">
                <el-form-item label="MAIL_FROM"><el-input v-model="form.mail_from" /></el-form-item>
                <el-form-item label="REQUIRE_EMAIL_VERIFICATION">
                  <el-switch v-model="form.require_email_verification" active-value="1" inactive-value="0" />
                </el-form-item>
                <el-form-item label="SMTP_HOST"><el-input v-model="form.smtp_host" /></el-form-item>
                <el-form-item label="SMTP_PORT"><el-input v-model="form.smtp_port" /></el-form-item>
              </el-col>
              <el-col :span="12">
                <el-form-item label="SMTP_USER"><el-input v-model="form.smtp_user" /></el-form-item>
                <el-form-item label="SMTP_PASS"><el-input v-model="form.smtp_pass" type="password" show-password /></el-form-item>
                <el-form-item label="SMTP_SECURE"><el-input v-model="form.smtp_secure" placeholder="tls/ssl" /></el-form-item>
              </el-col>
            </el-row>
            <el-button type="primary" size="large" :disabled="hasBlockingError" @click="submit">开始安装</el-button>
          </el-form>
        </el-card>
      </el-main>
    </el-container>`,
  data: () => ({
    store,
    form: {
      username: '', email: '', password: '', base_url: API_BASE,
      db_host: '127.0.0.1', db_port: '3306', db_name: 'yggdrasil', db_user: 'root', db_pass: '',
      mail_from: '', require_email_verification: '1',
      smtp_host: '', smtp_port: '587', smtp_user: '', smtp_pass: '', smtp_secure: 'tls',
    },
  }),
  computed: {
    hasBlockingError() { return store.envChecks.some((c) => c.required && !c.ok); },
  },
  methods: {
    async submit() {
      await api.post('/api/install', this.form);
      store.installed = true;
      try { await loadOAuthProviders(); } catch { /* ignore */ }
      ElementPlus.ElMessage.success('安装成功，请登录');
      this.$router.push('/login');
    },
    async testDb() {
      const { db_host, db_port, db_name, db_user, db_pass } = this.form;
      await api.post('/api/install/test-db', { db_host, db_port, db_name, db_user, db_pass });
      ElementPlus.ElMessage.success('数据库连接成功');
    },
  },
};

const VerifyEmailView = {
  template: '<div class="center-msg">{{ message }}</div>',
  data: () => ({ message: '正在验证…' }),
  async created() {
    const token = this.$route.query.token;
    if (!token) {
      this.message = '缺少验证参数';
      ElementPlus.ElMessage.error('缺少验证参数');
      return;
    }
    try {
      await api.post('/api/verify-email', { token });
      this.message = '验证成功，正在跳转到登录页…';
      ElementPlus.ElMessage.success('验证成功');
      setTimeout(() => this.$router.push('/login'), 900);
    } catch {
      this.message = '验证失败';
    }
  },
};

const MsCallbackView = {
  template: '<div class="center-msg">{{ message }}</div>',
  data: () => ({ message: '正在验证…' }),
  async created() {
    const { code, state } = this.$route.query;
    if (!code || !state) {
      this.message = '缺少回调参数';
      ElementPlus.ElMessage.error('缺少回调参数');
      return;
    }
    if (!localStorage.getItem('accessToken')) {
      this.message = '未登录，请先登录控制台';
      ElementPlus.ElMessage.warning('未登录，请先登录控制台');
      this.$router.push('/login');
      return;
    }
    try {
      await api.post('/api/official/ms/exchange', { code, state });
      this.message = '验证成功，正在跳转…';
      ElementPlus.ElMessage.success('验证成功');
      setTimeout(() => this.$router.push('/dashboard/official'), 900);
    } catch {
      this.message = '验证失败';
    }
  },
};

/* ------------------------------------------------------------------ */
/* 路由与应用                                                          */
/* ------------------------------------------------------------------ */
const routes = [
  { path: '/', redirect: '/login' },
  { path: '/install', component: InstallView, meta: { title: '安装向导 — MCSOG Skin Server' } },
  { path: '/verify-email', component: VerifyEmailView, meta: { title: '邮箱验证 — MCSOG Skin Server' } },
  { path: '/ms-callback', component: MsCallbackView, meta: { title: '正版验证回调 — MCSOG Skin Server' } },
  { path: '/login', component: LoginView, meta: { title: '登录 — MCSOG Skin Server' } },
  { path: '/register', component: RegisterView, meta: { title: '注册账号 — MCSOG Skin Server' } },
  { path: '/oauth-bind', component: OAuthBindView, meta: { title: '绑定第三方账号 — MCSOG Skin Server' } },
  { path: '/auth-callback', component: AuthCallbackView, meta: { title: '登录处理中 — MCSOG Skin Server' } },
  {
    path: '/dashboard',
    component: DashboardLayout,
    redirect: '/dashboard/profiles',
    children: [
      { path: 'profiles', component: ProfilesView, meta: { auth: true, title: '角色与皮肤 — MCSOG Skin Server' } },
      { path: 'official', component: OfficialView, meta: { auth: true, title: '正版验证 — MCSOG Skin Server' } },
      { path: 'integration', component: IntegrationView, meta: { auth: true, title: '启动器接入 — MCSOG Skin Server' } },
      { path: 'oauth-management', component: OAuthManagementView, meta: { auth: true, title: '第三方账号 — MCSOG Skin Server' } },
      { path: 'users', component: UsersAdminView, meta: { auth: true, admin: true, title: '用户管理 — MCSOG Skin Server' } },
      { path: 'oauth', component: OAuthAdminView, meta: { auth: true, admin: true, title: 'OAuth 配置 — MCSOG Skin Server' } },
      { path: 'settings', component: SettingsAdminView, meta: { auth: true, admin: true, title: '系统配置 — MCSOG Skin Server' } },
    ],
  },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

const router = VueRouter.createRouter({ history: VueRouter.createWebHistory(), routes });

router.afterEach((to) => {
  document.title = to.meta?.title || 'MCSOG Skin Server';
});

let sessionReady = null;
router.beforeEach(async (to) => {
  if (!sessionReady) sessionReady = initSession();
  await sessionReady;
  // 未安装：强制进入安装向导
  if (store.installed === false) {
    return to.path === '/install' ? true : '/install';
  }
  // 已安装：不再展示安装页
  if (to.path === '/install') return '/login';
  if (to.meta?.auth && !store.user) return '/login';
  if (to.meta?.admin && store.user?.role !== 'admin') return '/dashboard/profiles';
  if ((to.path === '/login' || to.path === '/register') && store.user) return '/dashboard/profiles';
});

const app = Vue.createApp({
  template: '<div v-loading="store.loading"><router-view /></div>',
  data: () => ({ store }),
});
app.use(ElementPlus);
app.use(router);
app.mount('#app');
