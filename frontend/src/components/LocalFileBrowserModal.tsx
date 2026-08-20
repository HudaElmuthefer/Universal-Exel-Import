import { useCallback, useEffect, useMemo, useState } from "react";
import { api } from "../api/client";
import ButtonSpinner from "./ButtonSpinner";
import { useLanguage } from "../context/LanguageContext";
import type { FilesystemEntry, FilesystemListing, QuickAccessLocation } from "../types";

interface Props {
  onSelect: (path: string) => void;
  onClose: () => void;
}

type SortKey = "name" | "modified_at" | "type" | "size_bytes";
type SortDir = "asc" | "desc";

interface NavState {
  history: (string | null)[];
  index: number;
}

function formatSize(bytes: number | null | undefined, t: (k: string) => string): string {
  if (bytes === null || bytes === undefined) return "—";
  if (bytes < 1024) return `${bytes} ${t("fb.bytes")}`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} ${t("fb.kb")}`;
  if (bytes < 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} ${t("fb.mb")}`;
  return `${(bytes / (1024 * 1024 * 1024)).toFixed(1)} ${t("fb.gb")}`;
}

function formatDate(iso: string | null | undefined, lang: string): string {
  if (!iso) return "—";
  try {
    return new Intl.DateTimeFormat(lang === "ar" ? "ar-SA" : "en-US", {
      dateStyle: "short",
      timeStyle: "short",
    }).format(new Date(iso));
  } catch {
    return iso;
  }
}

function entryTypeLabel(entry: FilesystemEntry, t: (k: string) => string): string {
  if (entry.is_dir) return t("fb.typeFolder");
  if (entry.is_db_file) return t("fb.typeDatabase");
  if (entry.extension) return `${entry.extension.toUpperCase()} ${t("fb.typeFile")}`;
  return t("fb.typeFile");
}

function entryIcon(entry: FilesystemEntry): string {
  if (entry.is_dir) return "📁";
  if (entry.is_db_file) return "🗄️";
  return "📄";
}

function buildBreadcrumbs(path: string | null, thisPcLabel: string): { label: string; path: string | null }[] {
  if (!path) return [{ label: thisPcLabel, path: null }];

  if (/^[A-Za-z]:\\/.test(path)) {
    const crumbs: { label: string; path: string | null }[] = [{ label: thisPcLabel, path: null }];
    const normalized = path.replace(/\\+$/, "");
    const parts = normalized.split("\\").filter(Boolean);
    if (parts.length === 0) return crumbs;

    let cumulative = `${parts[0]}\\`;
    crumbs.push({ label: parts[0], path: cumulative });
    for (let i = 1; i < parts.length; i++) {
      cumulative += parts[i];
      crumbs.push({ label: parts[i], path: cumulative });
      cumulative += "\\";
    }
    return crumbs;
  }

  const parts = path.split("/").filter(Boolean);
  const crumbs: { label: string; path: string | null }[] = [{ label: "/", path: "/" }];
  let cumulative = "";
  for (const part of parts) {
    cumulative += `/${part}`;
    crumbs.push({ label: part, path: cumulative });
  }
  return crumbs;
}

export default function LocalFileBrowserModal({ onSelect, onClose }: Props) {
  const { t, lang } = useLanguage();
  const [path, setPath] = useState<string | null>(null);
  const [listing, setListing] = useState<FilesystemListing | null>(null);
  const [drives, setDrives] = useState<FilesystemEntry[]>([]);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<FilesystemEntry | null>(null);
  const [sortKey, setSortKey] = useState<SortKey>("name");
  const [sortDir, setSortDir] = useState<SortDir>("asc");
  const [nav, setNav] = useState<NavState>({ history: [null], index: 0 });
  const [quickAccess, setQuickAccess] = useState<QuickAccessLocation[]>([]);

  const fetchListing = useCallback(async (p: string | null) => {
    setLoading(true);
    setSearch("");
    setSelected(null);
    const query = p ? `?path=${encodeURIComponent(p)}` : "";
    try {
      const data = await api.get<FilesystemListing>(`/discovery/browse${query}`);
      setListing(data);
      setPath(p);
      if (data.quick_access?.length) {
        setQuickAccess(data.quick_access);
      }
      if (p === null) {
        setDrives(data.entries.filter((e) => e.is_dir));
      }
    } finally {
      setLoading(false);
    }
  }, []);

  const navigateTo = useCallback(
    (p: string | null) => {
      setNav((prev) => {
        const base = prev.history.slice(0, prev.index + 1);
        const nextHistory = base[base.length - 1] === p ? base : [...base, p];
        return { history: nextHistory, index: nextHistory.length - 1 };
      });
      void fetchListing(p);
    },
    [fetchListing]
  );

  const goBack = useCallback(() => {
    setNav((prev) => {
      if (prev.index <= 0) return prev;
      const nextIndex = prev.index - 1;
      void fetchListing(prev.history[nextIndex]);
      return { ...prev, index: nextIndex };
    });
  }, [fetchListing]);

  const goForward = useCallback(() => {
    setNav((prev) => {
      if (prev.index >= prev.history.length - 1) return prev;
      const nextIndex = prev.index + 1;
      void fetchListing(prev.history[nextIndex]);
      return { ...prev, index: nextIndex };
    });
  }, [fetchListing]);

  const goUp = useCallback(() => {
    if (listing?.parent) {
      navigateTo(listing.parent);
    } else if (path) {
      navigateTo(null);
    }
  }, [listing?.parent, path, navigateTo]);

  function toggleSort(key: SortKey) {
    if (sortKey === key) {
      setSortDir((d) => (d === "asc" ? "desc" : "asc"));
    } else {
      setSortKey(key);
      setSortDir("asc");
    }
  }

  useEffect(() => {
    void fetchListing(null);
  }, [fetchListing]);

  const filteredEntries = useMemo(() => {
    if (!listing) return [];
    let entries = [...listing.entries];
    if (search.trim()) {
      const q = search.trim().toLowerCase();
      entries = entries.filter((e) => e.name.toLowerCase().includes(q));
    }
    entries.sort((a, b) => {
      if (a.is_dir !== b.is_dir) {
        return a.is_dir ? -1 : 1;
      }
      let cmp = 0;
      if (sortKey === "name") {
        cmp = a.name.localeCompare(b.name, undefined, { sensitivity: "base" });
      } else if (sortKey === "modified_at") {
        cmp = (a.modified_at ?? "").localeCompare(b.modified_at ?? "");
      } else if (sortKey === "type") {
        cmp = entryTypeLabel(a, t).localeCompare(entryTypeLabel(b, t));
      } else if (sortKey === "size_bytes") {
        cmp = (a.size_bytes ?? -1) - (b.size_bytes ?? -1);
      }
      return sortDir === "asc" ? cmp : -cmp;
    });
    return entries;
  }, [listing, search, sortKey, sortDir, t]);

  const breadcrumbs = buildBreadcrumbs(path, t("fb.thisPc"));
  const canGoBack = nav.index > 0;
  const canGoForward = nav.index < nav.history.length - 1;
  const canGoUp = Boolean(path);

  function handleEntryActivate(entry: FilesystemEntry) {
    if (entry.is_dir) {
      navigateTo(entry.path);
    } else {
      onSelect(entry.path);
    }
  }

  function sortIndicator(key: SortKey): string {
    if (sortKey !== key) return "";
    return sortDir === "asc" ? " ▲" : " ▼";
  }

  return (
    <div className="modal-overlay" onClick={onClose}>
      <div className="explorer-modal" onClick={(e) => e.stopPropagation()}>
        <div className="explorer-titlebar">
          <strong>{t("fb.title")}</strong>
          <button type="button" className="explorer-icon-btn" onClick={onClose} aria-label={t("common.cancel")}>
            ✕
          </button>
        </div>

        <div className="explorer-toolbar">
          <div className="explorer-nav-btns">
            <button type="button" className="explorer-icon-btn" disabled={!canGoBack} onClick={goBack} title={t("fb.back")}>
              ←
            </button>
            <button type="button" className="explorer-icon-btn" disabled={!canGoForward} onClick={goForward} title={t("fb.forward")}>
              →
            </button>
            <button type="button" className="explorer-icon-btn" disabled={!canGoUp} onClick={goUp} title={t("fb.up")}>
              ↑
            </button>
            <button type="button" className="explorer-icon-btn" onClick={() => void fetchListing(path)} title={t("fb.refresh")}>
              ↻
            </button>
          </div>
          <div className="explorer-address-bar" dir="ltr">
            {breadcrumbs.map((crumb, i) => (
              <span key={`${crumb.path ?? "root"}-${i}`} className="explorer-breadcrumb-wrap">
                {i > 0 && <span className="explorer-breadcrumb-sep">›</span>}
                <button type="button" className="explorer-breadcrumb" onClick={() => navigateTo(crumb.path)}>
                  {crumb.label}
                </button>
              </span>
            ))}
          </div>
          <input
            className="explorer-search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t("fb.searchPlaceholder")}
          />
        </div>

        <div className="explorer-main">
          <aside className="explorer-sidebar">
            <div className="explorer-sidebar-section">
              <div className="explorer-sidebar-heading">{t("fb.quickAccess")}</div>
              {quickAccess.map((loc) => (
                <button
                  key={loc.id}
                  type="button"
                  className={`explorer-sidebar-item ${path === loc.path ? "active" : ""}`}
                  onClick={() => navigateTo(loc.path)}
                >
                  <span className="explorer-sidebar-icon">⭐</span>
                  {t(`fb.location.${loc.id}`)}
                </button>
              ))}
            </div>
            <div className="explorer-sidebar-section">
              <div className="explorer-sidebar-heading">{t("fb.thisPc")}</div>
              <button
                type="button"
                className={`explorer-sidebar-item ${path === null ? "active" : ""}`}
                onClick={() => navigateTo(null)}
              >
                <span className="explorer-sidebar-icon">🖥️</span>
                {t("fb.availableDrives")}
              </button>
              {drives.map((drive) => (
                <button
                  key={drive.path}
                  type="button"
                  className={`explorer-sidebar-item ${path === drive.path ? "active" : ""}`}
                  onClick={() => navigateTo(drive.path)}
                >
                  <span className="explorer-sidebar-icon">💽</span>
                  {drive.name}
                </button>
              ))}
            </div>
          </aside>

          <div className="explorer-content">
            {loading && (
              <div className="explorer-loading">
                <ButtonSpinner /> {t("common.loading")}
              </div>
            )}

            {!loading && listing?.error && <div className="alert error">{listing.error}</div>}

            {!loading && listing && !listing.error && (
              <table className="explorer-table">
                <thead>
                  <tr>
                    <th>
                      <button type="button" className="explorer-sort-btn" onClick={() => toggleSort("name")}>
                        {t("fb.colName")}
                        {sortIndicator("name")}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="explorer-sort-btn" onClick={() => toggleSort("modified_at")}>
                        {t("fb.colModified")}
                        {sortIndicator("modified_at")}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="explorer-sort-btn" onClick={() => toggleSort("type")}>
                        {t("fb.colType")}
                        {sortIndicator("type")}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="explorer-sort-btn" onClick={() => toggleSort("size_bytes")}>
                        {t("fb.colSize")}
                        {sortIndicator("size_bytes")}
                      </button>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {filteredEntries.length === 0 && (
                    <tr>
                      <td colSpan={4} className="explorer-empty">
                        {t("common.noContent")}
                      </td>
                    </tr>
                  )}
                  {filteredEntries.map((entry) => (
                    <tr
                      key={entry.path}
                      className={`explorer-row ${selected?.path === entry.path ? "selected" : ""}`}
                      onClick={() => setSelected(entry)}
                      onDoubleClick={() => handleEntryActivate(entry)}
                    >
                      <td className="explorer-name-cell">
                        <span className="explorer-entry-icon">{entryIcon(entry)}</span>
                        <span>{entry.name}</span>
                      </td>
                      <td>{formatDate(entry.modified_at, lang)}</td>
                      <td>{entryTypeLabel(entry, t)}</td>
                      <td>{entry.is_dir ? "—" : formatSize(entry.size_bytes, t)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </div>

        <div className="explorer-statusbar">
          <span>{t("fb.itemCount", { count: filteredEntries.length })}</span>
          {selected && (
            <span className="explorer-status-path" dir="ltr">
              {selected.path}
            </span>
          )}
        </div>

        <div className="explorer-footer">
          <button type="button" className="button-secondary" onClick={onClose}>
            {t("common.cancel")}
          </button>
          {path && (
            <button type="button" onClick={() => onSelect(path)}>
              {t("fb.chooseFolder")}
            </button>
          )}
          {selected && !selected.is_dir && (
            <button type="button" onClick={() => onSelect(selected.path)}>
              {t("fb.chooseFile")}
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
