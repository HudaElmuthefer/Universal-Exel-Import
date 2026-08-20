import { useEffect, useState } from "react";
import { api } from "../api/client";
import type { DiscoveryResult, TableDetail, TableSummary, TargetSystem } from "../types";
import ButtonSpinner from "../components/ButtonSpinner";
import LocalFileBrowserModal from "../components/LocalFileBrowserModal";
import { tExplanation, tTableDescription, useLanguage } from "../context/LanguageContext";

type View = "list" | "add" | "detail";
type AddStep = "choose" | "remote-input" | "detected" | "manual";

const DB_TYPE_LABELS: Record<string, string> = {
  mysql: "MySQL",
  mariadb: "MariaDB",
  sqlite: "SQLite",
  postgresql: "PostgreSQL",
  sqlserver: "SQL Server",
  oracle: "Oracle",
};

export default function ChooseSystem() {
  const { t, lang } = useLanguage();
  const [view, setView] = useState<View>("list");
  const [systems, setSystems] = useState<TargetSystem[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [addStep, setAddStep] = useState<AddStep>("choose");
  const [showBrowser, setShowBrowser] = useState(false);
  const [browserTarget, setBrowserTarget] = useState<"wizard" | "manual">("wizard");
  const [programFolder, setProgramFolder] = useState("");
  const [remoteUrl, setRemoteUrl] = useState("https://");
  const [analyzing, setAnalyzing] = useState(false);
  const [detection, setDetection] = useState<DiscoveryResult | null>(null);
  const [sourceMode, setSourceMode] = useState<"local" | "remote">("local");

  const [manualForm, setManualForm] = useState({
    name: "",
    code: "",
    environment: "development" as string,
    connection_mode: "direct_database" as string,
    database_type: "sqlite",
    host: "127.0.0.1",
    port: 3306,
    database_name: "",
    username: "",
    password: "",
    base_url: "",
    api_url: "",
  });

  const [selected, setSelected] = useState<TargetSystem | null>(null);
  const [testResult, setTestResult] = useState<{ success: boolean; message: string } | null>(null);
  const [testing, setTesting] = useState(false);
  const [tables, setTables] = useState<TableSummary[] | null>(null);
  const [selectedTable, setSelectedTable] = useState<TableDetail | null>(null);

  function loadSystems() {
    setLoading(true);
    api
      .get<TargetSystem[]>("/target-systems")
      .then(setSystems)
      .catch((e) => setError(e.message))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    loadSystems();
  }, []);

  function startAdd() {
    setView("add");
    setAddStep("choose");
    setDetection(null);
    setError(null);
    setManualForm((f) => ({ ...f, name: "", code: "" }));
  }

  function slugifyCode(name: string): string {
    const slug = name
      .trim()
      .toLowerCase()
      .replace(/\s+/g, "_")
      .replace(/[^\w-]/g, "")
      .slice(0, 100);
    return slug || "system";
  }

  async function analyzeLocalPath(path: string, forManual = false) {
    setAnalyzing(true);
    setError(null);
    try {
      const result = await api.post<DiscoveryResult>("/discovery/local", { path });
      setDetection(result);
      applyPrefill(result.prefill);

      const detectedFolder =
        typeof result.prefill.program_folder === "string"
          ? result.prefill.program_folder
          : /\.(exe|dll|bat|cmd)$/i.test(path)
            ? path.replace(/[/\\][^/\\]+$/, "")
            : path;
      setProgramFolder(detectedFolder);

      if (forManual) {
        const folderName = detectedFolder.split(/[/\\]/).filter(Boolean).pop() ?? "";
        setManualForm((f) => ({
          ...f,
          name: f.name || folderName,
          code: f.code || slugifyCode(folderName),
          database_type: (result.prefill.database_type as string) || f.database_type,
          database_name: result.prefill.database_name ? String(result.prefill.database_name) : f.database_name,
        }));
      } else {
        setAddStep("detected");
      }

      return result;
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.analyzeFailed"));
      return null;
    } finally {
      setAnalyzing(false);
    }
  }

  async function handleLocalPathSelected(path: string) {
    setShowBrowser(false);
    setSourceMode("local");
    await analyzeLocalPath(path, browserTarget === "manual");
  }

  async function handleAnalyzeRemote() {
    setSourceMode("remote");
    setAnalyzing(true);
    setError(null);
    try {
      const result = await api.post<DiscoveryResult>("/discovery/remote", { url: remoteUrl });
      setDetection(result);
      applyPrefill(result.prefill);
      setAddStep("detected");
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.analyzeFailed"));
    } finally {
      setAnalyzing(false);
    }
  }

  function applyPrefill(prefill: Record<string, unknown>) {
    setManualForm((f) => ({ ...f, ...prefill } as typeof f));
  }

  function goManual() {
    if (detection?.prefill.program_folder) {
      setProgramFolder(String(detection.prefill.program_folder));
    }
    setAddStep("manual");
  }

  async function handleSaveSystem() {
    setError(null);
    const payload = {
      ...manualForm,
      code: manualForm.code.trim() || slugifyCode(manualForm.name),
    };
    if (sourceMode === "local" && payload.database_type === "sqlite" && !payload.database_name) {
      setError(t("cs.noDbDetectedYet"));
      return;
    }
    try {
      const created = await api.post<TargetSystem>("/target-systems", payload);
      setView("detail");
      setSelected(created);
      setTestResult(null);
      setTables(null);
      setSelectedTable(null);
      loadSystems();
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.saveFailed"));
    }
  }

  function openDetail(system: TargetSystem) {
    setSelected(system);
    setView("detail");
    setTestResult(null);
    setTables(null);
    setSelectedTable(null);
  }

  async function handleTest() {
    if (!selected) return;
    setTesting(true);
    setError(null);
    try {
      const result = await api.post<{ success: boolean; message: string }>(
        `/target-systems/${selected.id}/test-connection`
      );
      setTestResult(result);
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.testFailed"));
    } finally {
      setTesting(false);
    }
  }

  async function handleDiscoverTables() {
    if (!selected) return;
    try {
      const result = await api.get<{ tables: string[]; table_summaries?: TableSummary[] }>(
        `/target-systems/${selected.id}/schema/tables`
      );
      const summaries =
        result.table_summaries ??
        result.tables.map((name) => ({
          name,
          description: name,
          field_count: 0,
        }));
      setTables(summaries);
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.discoverFailed"));
    }
  }

  async function handleSelectTable(table: string) {
    if (!selected) return;
    try {
      const detail = await api.get<TableDetail>(`/target-systems/${selected.id}/schema/tables/${table}`);
      setSelectedTable(detail);
    } catch (e) {
      setError(e instanceof Error ? e.message : t("cs.tableDetailFailed"));
    }
  }

  // ---------------------------------------------------------------- LIST VIEW
  if (view === "list") {
    return (
      <div className="page">
        <div className="page-header">
          <div className="page-intro" style={{ marginBottom: 0 }}>
            <h1>{t("cs.title")}</h1>
          </div>
          <button onClick={startAdd}>{t("cs.addProgram")}</button>
        </div>
        {error && <div className="alert error">{error}</div>}
        {loading && <p>{t("common.loading")}</p>}
        {!loading && systems.length === 0 && <p>{t("cs.noSystems")}</p>}
        <div className="icon-grid">
          {systems.map((s) => (
            <div key={s.id} className="icon-card" onClick={() => openDetail(s)}>
              <span className="icon-emoji">🗄️</span>
              <strong>{s.name}</strong>
              <div className="subtitle">{s.connection?.database_type ?? s.connection_mode}</div>
            </div>
          ))}
        </div>
      </div>
    );
  }

  // ---------------------------------------------------------------- ADD VIEW
  if (view === "add") {
    return (
      <div className="page">
        <div className="page-header">
          <div className="page-intro" style={{ marginBottom: 0 }}>
            <h1>{t("cs.addProgramTitle")}</h1>
          </div>
          <button className="button-secondary" onClick={() => setView("list")}>
            {t("common.cancel")}
          </button>
        </div>
        <p className="subtitle">{t("cs.wizardSubtitle")}</p>
        {error && <div className="alert error">{error}</div>}

        {addStep === "choose" && (
          <div className="option-cards">
            <div className="option-card">
              <span className="icon-emoji">🖥️</span>
              <h3>{t("cs.localCardTitle")}</h3>
              <p className="subtitle">{t("cs.localCardSubtitle")}</p>
              <button onClick={() => { setBrowserTarget("wizard"); setShowBrowser(true); }}>{t("cs.browse")}</button>
            </div>
            <div className="option-card">
              <span className="icon-emoji">☁️</span>
              <h3>{t("cs.remoteCardTitle")}</h3>
              <input
                value={remoteUrl}
                onChange={(e) => setRemoteUrl(e.target.value)}
                placeholder="https://example.com"
                style={{ width: "100%", marginBottom: 12 }}
              />
              <button onClick={handleAnalyzeRemote} disabled={analyzing}>
                {analyzing ? (
                  <>
                    <ButtonSpinner /> {t("common.loading")}
                  </>
                ) : (
                  t("cs.analyzeConnection")
                )}
              </button>
            </div>
          </div>
        )}

        {analyzing && <p>{t("common.loading")}</p>}

        {addStep === "detected" && detection && (
          <div className="card" style={{ marginTop: 20 }}>
            <h2>{t("cs.discoveryResult")}</h2>
            <p>
              <strong>{t("cs.detectedType")}</strong>
              {DB_TYPE_LABELS[detection.type] ?? t("cs.dbTypeUnknown")}
            </p>
            <div className="confidence-bar">
              <div className="confidence-fill" style={{ width: `${detection.confidence * 100}%` }} />
            </div>
            <p className="subtitle">
              {t("cs.confidence")}
              {Math.round(detection.confidence * 100)}%
            </p>
            <div className={`alert ${detection.confidence > 0 ? "success" : "warn"}`}>{tExplanation(detection, lang)}</div>

            {detection.files_found && detection.files_found.length > 0 && (
              <details>
                <summary>{t("cs.filesFoundInFolder")}</summary>
                <ul>
                  {detection.files_found.map((f) => (
                    <li key={f}>{f}</li>
                  ))}
                </ul>
              </details>
            )}

            <div style={{ display: "flex", gap: 10, marginTop: 12 }}>
              {detection.confidence > 0 && (
                <button onClick={goManual}>{t("cs.continue")}</button>
              )}
              <button className="button-secondary" onClick={goManual}>
                {t("cs.manualSetup")}
              </button>
            </div>
          </div>
        )}

        {addStep === "manual" && (
          <div className="card form-grid" style={{ marginTop: 20 }}>
            <label>
              {t("cs.systemName")}
              <input
                required
                value={manualForm.name}
                onChange={(e) => setManualForm((f) => ({ ...f, name: e.target.value }))}
              />
            </label>
            <label>
              {t("cs.systemCode")}
              <input
                required
                value={manualForm.code}
                placeholder="melak"
                onChange={(e) => setManualForm((f) => ({ ...f, code: e.target.value }))}
              />
              <span className="subtitle" style={{ fontWeight: "normal", marginTop: 4 }}>
                {t("cs.systemCodeHint")}
              </span>
            </label>
            <label>
              {t("cs.environment")}
              <select
                value={manualForm.environment}
                onChange={(e) => setManualForm((f) => ({ ...f, environment: e.target.value }))}
              >
                <option value="development">{t("cs.envDevelopment")}</option>
                <option value="testing">{t("cs.envTesting")}</option>
                <option value="production">{t("cs.envProduction")}</option>
              </select>
            </label>

            {sourceMode === "remote" ? (
              <>
                <label>
                  {t("cs.connectionMode")}
                  <select
                    value={manualForm.connection_mode}
                    onChange={(e) => setManualForm((f) => ({ ...f, connection_mode: e.target.value }))}
                  >
                    <option value="rest_api">REST API</option>
                    <option value="graphql_api">GraphQL API</option>
                    <option value="direct_database">{t("cs.directDatabase")}</option>
                  </select>
                </label>
                <label>
                  {t("cs.baseUrl")}
                  <input
                    value={manualForm.base_url || remoteUrl}
                    onChange={(e) => setManualForm((f) => ({ ...f, base_url: e.target.value }))}
                  />
                </label>
              </>
            ) : (
              <>
                <label>
                  {t("cs.databaseType")}
                  <select
                    value={manualForm.database_type}
                    onChange={(e) => setManualForm((f) => ({ ...f, database_type: e.target.value }))}
                  >
                    <option value="sqlite">SQLite</option>
                    <option value="mysql">MySQL</option>
                    <option value="mariadb">MariaDB</option>
                  </select>
                </label>
                {manualForm.database_type === "sqlite" ? (
                  <div className="full-width">
                    <label>
                      {t("cs.programFolder")}
                      <div style={{ display: "flex", gap: 8, marginTop: 4 }}>
                        <input
                          readOnly
                          value={programFolder}
                          placeholder={t("cs.programFolderHint")}
                          style={{ flex: 1 }}
                        />
                        <button
                          type="button"
                          onClick={() => {
                            setBrowserTarget("manual");
                            setShowBrowser(true);
                          }}
                        >
                          {t("cs.browseProgramFolder")}
                        </button>
                      </div>
                    </label>
                    <label style={{ marginTop: 12 }}>
                      {t("cs.detectedDbPath")}
                      <input
                        readOnly
                        value={manualForm.database_name}
                        placeholder={t("cs.noDbDetectedYet")}
                      />
                    </label>
                    {detection && detection.type === "sqlite" && detection.confidence > 0 && (
                      <div className="alert success" style={{ marginTop: 8 }}>
                        {tExplanation(detection, lang)}
                      </div>
                    )}
                  </div>
                ) : (
                  <>
                    <label>
                      {t("common.host")}
                      <input
                        value={manualForm.host}
                        onChange={(e) => setManualForm((f) => ({ ...f, host: e.target.value }))}
                      />
                    </label>
                    <label>
                      {t("common.port")}
                      <input
                        type="number"
                        value={manualForm.port}
                        onChange={(e) => setManualForm((f) => ({ ...f, port: Number(e.target.value) }))}
                      />
                    </label>
                    <label>
                      {t("common.databaseName")}
                      <input
                        value={manualForm.database_name}
                        onChange={(e) => setManualForm((f) => ({ ...f, database_name: e.target.value }))}
                      />
                    </label>
                    <label>
                      {t("common.username")}
                      <input
                        value={manualForm.username}
                        onChange={(e) => setManualForm((f) => ({ ...f, username: e.target.value }))}
                      />
                    </label>
                    <label>
                      {t("common.password")}
                      <input
                        type="password"
                        value={manualForm.password}
                        onChange={(e) => setManualForm((f) => ({ ...f, password: e.target.value }))}
                      />
                    </label>
                  </>
                )}
              </>
            )}

            <button className="full-width" onClick={handleSaveSystem}>
              {t("common.save")}
            </button>
          </div>
        )}

        {showBrowser && (
          <LocalFileBrowserModal onClose={() => setShowBrowser(false)} onSelect={handleLocalPathSelected} />
        )}
      </div>
    );
  }

  // ---------------------------------------------------------------- DETAIL VIEW
  if (view === "detail" && selected) {
    return (
      <div className="page">
        <div className="page-header">
          <h1>{selected.name}</h1>
          <button className="button-secondary" onClick={() => setView("list")}>
            {t("cs.backToList")}
          </button>
        </div>
        <p className="subtitle">
          <code>{selected.code}</code> — {selected.connection?.database_type ?? "—"}
        </p>
        {error && <div className="alert error">{error}</div>}

        <div className="card">
          <h2>{t("cs.testConnection")}</h2>
          <button onClick={handleTest} disabled={testing}>
            {testing ? (
              <>
                <ButtonSpinner /> {t("common.loading")}
              </>
            ) : (
              t("cs.testConnection")
            )}
          </button>
          {testResult && (
            <div className={`alert ${testResult.success ? "success" : "error"}`}>
              <strong>{testResult.success ? t("common.success") : t("common.failed")}:</strong> {testResult.message}
            </div>
          )}
        </div>

        <div className="card">
          <h2>{t("cs.discoverSchema")}</h2>
          <button onClick={handleDiscoverTables}>{t("cs.discoverTables")}</button>
          {tables && (
            <div className="discover-layout">
              <ul className="table-list">
                {tables.map((tbl) => (
                  <li key={tbl.name}>
                    <button className="link-button table-list-link" onClick={() => handleSelectTable(tbl.name)}>
                      {tbl.name}
                    </button>
                    <div className="table-list-meta">
                      <span className="table-list-desc">{tTableDescription(tbl, lang)}</span>
                      {tbl.field_count > 0 && (
                        <span className="table-list-fields">
                          {t("cs.tableFieldCount", { count: tbl.field_count })}
                        </span>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
              {selectedTable && (
                <div className="table-detail">
                  <h3>{selectedTable.table}</h3>
                  <table className="data-table">
                    <thead>
                      <tr>
                        <th>{t("common.field")}</th>
                        <th>{t("common.type")}</th>
                        <th>Nullable</th>
                        <th>{t("common.primaryKey")}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {selectedTable.fields.map((f) => (
                        <tr key={f.name}>
                          <td>{f.name}</td>
                          <td>{f.type}</td>
                          <td>{f.nullable ? t("common.yes") : t("common.no")}</td>
                          <td>{selectedTable.primary_keys.includes(f.name) ? "✓" : ""}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}
        </div>
      </div>
    );
  }

  return null;
}
