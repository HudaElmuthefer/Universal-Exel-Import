import { useEffect, useState } from "react";
import { api } from "../api/client";
import ButtonSpinner from "../components/ButtonSpinner";
import { useLanguage } from "../context/LanguageContext";
import type { GeminiKeyStatus } from "../types";

interface UserRow {
  id: number;
  name: string;
  email: string;
  is_active: boolean;
  created_at: string;
  roles: { name: string }[];
}

interface UsersPage {
  data: UserRow[];
}

type View = "list" | "form";

export default function Permissions() {
  const { t } = useLanguage();
  const [view, setView] = useState<View>("list");
  const [users, setUsers] = useState<UserRow[]>([]);
  const [roles, setRoles] = useState<string[]>([]);
  const [search, setSearch] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [editingId, setEditingId] = useState<number | null>(null);

  const [geminiConfigured, setGeminiConfigured] = useState<boolean | null>(null);
  const [geminiKeyInput, setGeminiKeyInput] = useState("");
  const [savingKey, setSavingKey] = useState(false);
  const [settingsMessage, setSettingsMessage] = useState<{ type: "success" | "error"; text: string } | null>(null);

  const [form, setForm] = useState({
    name: "",
    email: "",
    password: "",
    role: "viewer",
    is_active: true,
  });

  function loadUsers() {
    setLoading(true);
    const q = search ? `?search=${encodeURIComponent(search)}` : "";
    api
      .get<UsersPage>(`/users${q}`)
      .then((res) => setUsers(res.data))
      .catch((e) => setError(e.message))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    loadUsers();
    api.get<string[]>("/roles").then(setRoles).catch(() => {});
    api
      .get<GeminiKeyStatus>("/settings/gemini-key")
      .then((r) => setGeminiConfigured(r.configured))
      .catch(() => setSettingsMessage({ type: "error", text: t("settings.statusLoadFailed") }));
  }, []);

  async function handleSaveGeminiKey() {
    if (!geminiKeyInput.trim()) return;
    setSavingKey(true);
    setSettingsMessage(null);
    try {
      const r = await api.post<GeminiKeyStatus>("/settings/gemini-key", { api_key: geminiKeyInput.trim() });
      setGeminiConfigured(r.configured);
      setGeminiKeyInput("");
      setSettingsMessage({ type: "success", text: t("settings.saveSuccess") });
    } catch (e) {
      setSettingsMessage({ type: "error", text: e instanceof Error ? e.message : t("settings.saveFailed") });
    } finally {
      setSavingKey(false);
    }
  }

  function startCreate() {
    setEditingId(null);
    setForm({ name: "", email: "", password: "", role: "viewer", is_active: true });
    setView("form");
  }

  function startEdit(u: UserRow) {
    setEditingId(u.id);
    setForm({ name: u.name, email: u.email, password: "", role: u.roles[0]?.name ?? "viewer", is_active: u.is_active });
    setView("form");
  }

  async function handleSubmit() {
    setError(null);
    try {
      if (editingId) {
        const payload: Record<string, unknown> = { ...form };
        if (!payload.password) delete payload.password;
        await api.put(`/users/${editingId}`, payload);
      } else {
        await api.post("/users", form);
      }
      setView("list");
      loadUsers();
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.saveFailed"));
    }
  }

  async function toggleActive(u: UserRow) {
    try {
      await api.put(`/users/${u.id}`, { is_active: !u.is_active });
      loadUsers();
    } catch (e) {
      setError(e instanceof Error ? e.message : t("perm.updateFailed"));
    }
  }

  if (view === "form") {
    return (
      <div className="page">
        <div className="page-header">
          <h1>{editingId ? t("perm.editUser") : t("perm.addUser")}</h1>
          <button className="button-secondary" onClick={() => setView("list")}>
            {t("back")}
          </button>
        </div>
        {error && <div className="alert error">{error}</div>}
        <div className="card form-grid">
          <label>
            {t("common.fullName")}
            <input value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
          </label>
          <label>
            {t("common.emailAddress")}
            <input
              type="email"
              value={form.email}
              onChange={(e) => setForm((f) => ({ ...f, email: e.target.value }))}
            />
          </label>
          <label>
            {t("common.password")} {editingId && t("perm.leaveBlankHint")}
            <input
              type="password"
              value={form.password}
              onChange={(e) => setForm((f) => ({ ...f, password: e.target.value }))}
            />
          </label>
          <label>
            {t("common.role")}
            <select value={form.role} onChange={(e) => setForm((f) => ({ ...f, role: e.target.value }))}>
              {roles.map((r) => (
                <option key={r} value={r}>
                  {r}
                </option>
              ))}
            </select>
          </label>
          <label>
            <input
              type="checkbox"
              checked={form.is_active}
              onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))}
              style={{ width: "auto", display: "inline-block", marginInlineEnd: 8 }}
            />
            {t("common.active")}
          </label>
          <button className="full-width" onClick={handleSubmit}>
            {t("common.save")}
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="page">
      <div className="page-header">
        <div className="page-intro" style={{ marginBottom: 0 }}>
          <h1>{t("perm.pageTitle")}</h1>
        </div>
        <button onClick={startCreate}>{t("perm.addUserBtn")}</button>
      </div>

      <div className="card" style={{ marginBottom: 20 }}>
        <h2>{t("settings.title")}</h2>
        <p className="subtitle">{t("settings.geminiKeyHint")}</p>
        {settingsMessage && <div className={`alert ${settingsMessage.type}`}>{settingsMessage.text}</div>}
        <div className="form-grid">
          <label>
            {t("settings.geminiKeyLabel")}{" "}
            {geminiConfigured !== null && (
              <span className={`badge ${geminiConfigured ? "badge-confidence-high" : "badge-confidence-low"}`}>
                {geminiConfigured ? t("settings.geminiConfigured") : t("settings.geminiNotConfigured")}
              </span>
            )}
            <input
              type="password"
              value={geminiKeyInput}
              onChange={(e) => setGeminiKeyInput(e.target.value)}
              placeholder={t("settings.geminiKeyPlaceholder")}
            />
          </label>
          <button onClick={handleSaveGeminiKey} disabled={savingKey || !geminiKeyInput.trim()}>
            {savingKey ? (
              <>
                <ButtonSpinner /> {t("common.loading")}
              </>
            ) : (
              t("settings.save")
            )}
          </button>
        </div>
      </div>

      <input
        placeholder={t("perm.searchPlaceholder")}
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        onKeyDown={(e) => e.key === "Enter" && loadUsers()}
        style={{ marginBottom: 12, width: 260 }}
      />
      {error && <div className="alert error">{error}</div>}
      {loading && <p>{t("common.loading")}</p>}
      {!loading && (
        <table className="data-table">
          <thead>
            <tr>
              <th>{t("common.name")}</th>
              <th>{t("common.email")}</th>
              <th>{t("common.role")}</th>
              <th>{t("common.status")}</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {users.map((u) => (
              <tr key={u.id}>
                <td>{u.name}</td>
                <td>{u.email}</td>
                <td>{u.roles.map((r) => r.name).join(", ")}</td>
                <td>{u.is_active ? t("common.active") : t("common.inactive")}</td>
                <td style={{ display: "flex", gap: 8 }}>
                  <button className="link-button" onClick={() => startEdit(u)}>
                    {t("common.edit")}
                  </button>
                  <button className="link-button" onClick={() => toggleActive(u)}>
                    {u.is_active ? t("perm.disable") : t("perm.enable")}
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  );
}
