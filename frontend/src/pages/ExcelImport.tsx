import { useEffect, useRef, useState, Fragment } from "react";
import { api } from "../api/client";
import ButtonSpinner from "../components/ButtonSpinner";
import { tMessage, translateServer, useLanguage } from "../context/LanguageContext";
import SplitColumnModal from "../components/SplitColumnModal";
import { takePendingFile } from "../utils/pendingFile";
import type {
  ExecuteResponse,
  FieldInfo,
  MappingEditResponse,
  MappingDisambiguationContext,
  MappingChatContext,
  MappingValue,
  MatchCandidate,
  PreviewResponse,
  PreviewRow,
  ProposeMappingResponse,
  QualityWarning,
  RowDecision,
  SplitRule,
  SplitSuggestion,
  SuggestTableResponse,
  TargetSystem,
  UploadResponse,
} from "../types";
import { isSplitRule } from "../types";

interface ChatEntry {
  from: "agent" | "user";
  text: string;
  smart?: boolean;
  applySplit?: SplitSuggestion;
  ambiguous?: MappingDisambiguationContext;
}

const TOKEN_KEY = "token";
const autoSuggestDone = new Set<string>();

function suggestSessionKey(systemId: number, storedPath: string): string {
  return `${systemId}:${storedPath}`;
}

function confidenceBadgeClass(confidence: number): string {
  if (confidence >= 0.9) return "badge-confidence-high";
  if (confidence > 0) return "badge-confidence-medium";
  return "badge-confidence-low";
}

function isImportableStatus(status: PreviewResponse["rows"][number]["status"]): boolean {
  return status === "new" || status === "quality_warning" || status === "merge";
}

/** Rows that need an explicit skip/create-new/merge choice before execute. */
function isDecisionStatus(status: PreviewResponse["rows"][number]["status"]): boolean {
  return status === "conflict" || status === "needs_decision";
}

function candidateLabel(candidate: MatchCandidate): string {
  const fields = candidate.existing_fields ?? {};
  const parts = Object.entries(fields)
    .filter(([, v]) => v !== null && v !== undefined && String(v).trim() !== "")
    .slice(0, 4)
    .map(([k, v]) => `${k}: ${v}`);
  return parts.join(" — ");
}

export default function ExcelImport() {
  const { t, lang } = useLanguage();
  const inputRef = useRef<HTMLInputElement>(null);
  const previewRef = useRef<HTMLDivElement>(null);
  const resultRef = useRef<HTMLDivElement>(null);

  const [systems, setSystems] = useState<TargetSystem[]>([]);
  const [systemId, setSystemId] = useState<number | "">("");
  const [tables, setTables] = useState<string[]>([]);
  const [table, setTable] = useState("");

  const [chat, setChat] = useState<ChatEntry[]>([
    { from: "agent", text: t("ei.welcomeChat") },
  ]);
  const [uploading, setUploading] = useState(false);
  const [upload, setUpload] = useState<UploadResponse | null>(null);
  const [sheetIndex] = useState(0);

  const [tableMode, setTableMode] = useState<"auto" | "manual">("auto");
  const [detectingTable, setDetectingTable] = useState(false);
  const [tableSuggestions, setTableSuggestions] = useState<SuggestTableResponse | null>(null);
  const suggestedForPath = useRef<string | null>(null);
  const suggestRequestId = useRef(0);

  const [proposing, setProposing] = useState(false);
  const [mappingResp, setMappingResp] = useState<ProposeMappingResponse | null>(null);
  const [mapping, setMapping] = useState<Record<string, MappingValue>>({});
  const [splitModalColumn, setSplitModalColumn] = useState<string | null>(null);

  const [mappingChat, setMappingChat] = useState<ChatEntry[]>([]);
  const [mappingChatInput, setMappingChatInput] = useState("");
  const [mappingChatSending, setMappingChatSending] = useState(false);
  const [mappingDisambiguation, setMappingDisambiguation] = useState<MappingDisambiguationContext | null>(null);
  const [mappingChatContext, setMappingChatContext] = useState<MappingChatContext>({
    last_excel_column: null,
    pending_split: false,
  });

  // User-chosen identity columns for record matching (mapping step): an
  // explicit key (employee number, national ID, ...) and/or which target
  // field(s) hold the full name -- more than one means the name is split
  // across columns (first/father/grandfather), joined in order.
  const [matchKeyFields, setMatchKeyFields] = useState<string[]>([]);
  const [nameMatchFields, setNameMatchFields] = useState<string[]>([]);

  const [previewing, setPreviewing] = useState(false);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [selectedRows, setSelectedRows] = useState<Set<number>>(new Set());
  const [approvedCleanups, setApprovedCleanups] = useState<Record<string, string>>({});
  const [ignoredCleanups, setIgnoredCleanups] = useState<Set<string>>(new Set());
  const [expandedQualityRows, setExpandedQualityRows] = useState<Set<number>>(new Set());
  // Per-row choice for a 'conflict'/'needs_decision' row, keyed by row_index.
  const [rowDecisions, setRowDecisions] = useState<Record<number, RowDecision>>({});

  const [executing, setExecuting] = useState(false);
  const [result, setResult] = useState<ExecuteResponse | null>(null);

  const [error, setError] = useState<string | null>(null);
  const sep = ", ";

  useEffect(() => {
    setChat((c) => (c.length === 1 ? [{ from: "agent", text: t("ei.welcomeChat") }] : c));
  }, [lang, t]);

  useEffect(() => {
    api.get<TargetSystem[]>("/target-systems").then(setSystems).catch(() => {});
  }, []);

  useEffect(() => {
    if (!systemId) {
      setTables([]);
      return;
    }
    api
      .get<{ tables: string[] }>(`/target-systems/${systemId}/schema/tables`)
      .then((r) => setTables(r.tables))
      .catch((e) => setError(e.message));
  }, [systemId]);

  useEffect(() => {
    setTable("");
    setTableSuggestions(null);
    suggestedForPath.current = null;
    suggestRequestId.current += 1;
    autoSuggestDone.clear();
  }, [systemId]);

  async function handleFileChange(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    if (file) await processFile(file);
  }

  // Consume a file handed off by the Home page's Living Agent (drag-and-drop
  // or its upload button) and kick off the same flow as a manual file pick.
  useEffect(() => {
    const pending = takePendingFile();
    if (pending) void processFile(pending);
  }, []);

  async function processFile(file: File) {
    setChat((c) => [...c, { from: "user", text: `${t("ei.uploadedFile")}: ${file.name}` }]);
    setUploading(true);
    setError(null);
    setMappingResp(null);
    setPreview(null);
    setResult(null);
    setUpload(null);
    setMapping({});
    setMappingChat([]);
    setMappingDisambiguation(null);
    setMappingChatContext({ last_excel_column: null, pending_split: false });
    setMatchKeyFields([]);
    setNameMatchFields([]);
    setRowDecisions({});
    if (tableMode === "auto") {
      setTable("");
      setTableSuggestions(null);
      suggestedForPath.current = null;
      suggestRequestId.current += 1;
      autoSuggestDone.clear();
    } else {
      setTableSuggestions(null);
      setDetectingTable(false);
    }

    try {
      const formData = new FormData();
      formData.append("file", file);
      const token = localStorage.getItem(TOKEN_KEY);
      const response = await fetch("http://127.0.0.1:8000/api/excel/upload", {
        method: "POST",
        headers: { Accept: "application/json", ...(token ? { Authorization: `Bearer ${token}` } : {}) },
        body: formData,
      });
      const data = await response.json();
      if (!response.ok) throw new Error(tMessage(data, lang) || t("ei.uploadFailed"));

      setUpload(data);
      setChat((c) => [...c, { from: "agent", text: tMessage(data, lang) }]);
    } catch (err) {
      const msg = err instanceof Error ? err.message : t("ei.uploadFailed");
      setError(msg);
      setChat((c) => [...c, { from: "agent", text: `${t("ei.errorPrefix")}: ${msg}` }]);
    } finally {
      setUploading(false);
      if (inputRef.current) inputRef.current.value = "";
    }
  }

  useEffect(() => {
    if (tableMode !== "auto") return;
    if (uploading || !upload || !systemId || table) return;
    const key = suggestSessionKey(systemId, upload.stored_path);
    if (autoSuggestDone.has(key)) return;
    autoSuggestDone.add(key);
    suggestedForPath.current = upload.stored_path;
    void handleSuggestTable();
  }, [upload, systemId, table, tableMode, uploading]);

  function handleTableModeChange(mode: "auto" | "manual") {
    if (mode === tableMode) return;
    setTableMode(mode);
    if (mode === "manual") {
      setDetectingTable(false);
      suggestRequestId.current += 1;
      return;
    }
    if (upload && systemId && !table) {
      suggestedForPath.current = null;
      void handleSuggestTable();
    }
  }

  function handleRedetectTable() {
    if (!upload || !systemId) return;
    const key = suggestSessionKey(systemId, upload.stored_path);
    autoSuggestDone.delete(key);
    suggestedForPath.current = null;
    suggestRequestId.current += 1;
    setTableSuggestions(null);
    void handleSuggestTable();
  }

  function uploadHeaders(sheet: UploadResponse["sheets"][number]): string[] {
    return sheet.headers.filter((h) => h != null && String(h).trim() !== "");
  }

  async function handleSuggestTable() {
    if (!upload || !systemId) return;
    const requestId = ++suggestRequestId.current;
    setDetectingTable(true);
    setError(null);
    try {
      const sheet = upload.sheets[sheetIndex];
      const resp = await api.post<SuggestTableResponse>("/import/suggest-table", {
        target_system_id: systemId,
        stored_path: upload.stored_path,
        sheet_name: sheet.name,
        sheet_index: sheetIndex,
        header_row: sheet.header_row,
        headers: uploadHeaders(sheet),
      });
      if (requestId !== suggestRequestId.current) return;
      setTableSuggestions(resp);

      const chatEntries: ChatEntry[] = [];
      if (!resp.best_table && resp.ai_status && resp.ai_status !== "used") {
        chatEntries.push({
          from: "agent",
          text: resp.ai_status === "unavailable" ? t("ei.tableAiUnavailable") : t("ei.tableAiFailed"),
        });
      }

      if (resp.best_table) {
        const top = resp.suggestions[0];
        setTable(resp.best_table);
        chatEntries.push({
          from: "agent",
          text: t("ei.tableAutoSelected", { table: top.table, matched: top.matched_columns, total: top.total_columns }),
        });
      } else if (resp.suggestions.length > 0) {
        setTable((current) => current || resp.suggestions[0].table);
        chatEntries.push({ from: "agent", text: t("ei.tableAmbiguous") });
      } else {
        chatEntries.push({ from: "agent", text: t("ei.tableNoMatch") });
      }

      if (chatEntries.length > 0) {
        setChat((c) => [...c, ...chatEntries]);
      }
    } catch (e) {
      if (requestId !== suggestRequestId.current) return;
      setError(e instanceof Error ? e.message : t("ei.suggestTableFailed"));
    } finally {
      if (requestId === suggestRequestId.current) {
        setDetectingTable(false);
      }
    }
  }

  function handleUseTable(tableName: string) {
    setTable(tableName);
  }

  function applySplitSuggestion(suggestion: SplitSuggestion) {
    const rule: SplitRule = {
      fields: suggestion.target_fields,
      delimiter: suggestion.delimiter ?? " ",
      arabic_name_aware: suggestion.arabic_name_aware ?? true,
    };
    setMapping((prev) => ({ ...prev, [suggestion.excel_column]: rule }));
    setMappingChat((c) => [
      ...c,
      {
        from: "agent",
        text: t("mchat.split", { column: suggestion.excel_column, fields: suggestion.target_fields.join(sep) }),
        smart: true,
      },
    ]);
  }

  async function handleProposeMapping() {
    if (!upload || !systemId || !table) return;
    setProposing(true);
    setError(null);
    try {
      const sheet = upload.sheets[sheetIndex];
      const resp = await api.post<ProposeMappingResponse>("/import/propose-mapping", {
        target_system_id: systemId,
        table,
        stored_path: upload.stored_path,
        sheet_name: sheet.name,
        sheet_index: sheetIndex,
        header_row: sheet.header_row,
        headers: uploadHeaders(sheet),
      });
      setMappingResp(resp);
      const initial: Record<string, MappingValue> = {};
      resp.mappings.forEach((m) => {
        if (m.target_field) initial[m.excel_column] = m.target_field;
      });
      setMapping(initial);

      const chatEntries: ChatEntry[] = [];
      if (resp.ai_status === "failed" || resp.ai_status === "unavailable") {
        const aiMsg =
          resp.ai_failure_reason === "quota"
            ? t("ei.mappingAiFailedQuota")
            : resp.ai_failure_reason === "timeout"
              ? t("ei.mappingAiFailedTimeout")
              : t("ei.mappingAiFailed");
        chatEntries.push({ from: "agent", text: aiMsg });
      }
      const mode = resp.source === "ai" ? t("ei.mappingProposedAI") : t("ei.mappingProposedDeterministic");
      chatEntries.push({
        from: "agent",
        text: `${t("ei.mappingProposedPrefix")} (${mode}). ${t("ei.mappingProposedSuffix")}`,
      });

      for (const suggestion of resp.split_suggestions ?? []) {
        chatEntries.push({
          from: "agent",
          smart: true,
          applySplit: suggestion,
          text: t("mchat.proactiveSplit", {
            column: suggestion.excel_column,
            fields: suggestion.target_fields.join(sep),
            confidence: Math.round(suggestion.confidence * 100),
            reason: suggestion.reason,
          }),
        });
      }

      if (chatEntries.length === 1) {
        chatEntries.push({
          from: "agent",
          text: t("mchat.hint"),
        });
      }

      setMappingChat(chatEntries);
      setChat((c) => [
        ...c,
        {
          from: "agent",
          text: `${t("ei.mappingProposedPrefix")} (${mode}). ${t("ei.mappingProposedSuffix")}`,
        },
      ]);
    } catch (e) {
      setError(e instanceof Error ? e.message : t("ei.proposeMappingFailed"));
    } finally {
      setProposing(false);
    }
  }

  async function submitMappingEdit(payload: {
    command: string;
    selected_choice?: string;
    disambiguation?: MappingDisambiguationContext;
  }) {
    if (!upload || !systemId || !table) return null;
    const sheet = upload.sheets[sheetIndex];
    return api.post<MappingEditResponse>("/import/interpret-mapping-edit", {
      target_system_id: systemId,
      table,
      excel_columns: uploadHeaders(sheet),
      command: payload.command,
      selected_choice: payload.selected_choice,
      disambiguation: payload.disambiguation,
      context: mappingChatContext,
    });
  }

  function applyContextUpdate(update?: MappingChatContext | null) {
    if (!update) return;
    setMappingChatContext({
      last_excel_column: update.last_excel_column ?? null,
      pending_split: Boolean(update.pending_split),
    });
  }

  function applyMappingEditResponse(resp: MappingEditResponse) {
    applyContextUpdate(resp.context_update ?? null);

    if (resp.action === "unavailable") {
      setMappingChat((c) => [...c, { from: "agent", text: t("mchat.aiUnavailable") }]);
      return;
    }

    if (resp.action === "ambiguous" && resp.choices && resp.choices.length >= 2) {
      const context: MappingDisambiguationContext = {
        excel_column: resp.excel_column,
        ambiguous_kind: resp.ambiguous_kind ?? "target_field",
        choices: resp.choices,
        pending_target_field: resp.pending_target_field ?? null,
      };
      setMappingDisambiguation(context);
      setMappingChat((c) => [
        ...c,
        {
          from: "agent",
          text:
            context.ambiguous_kind === "target_field"
              ? t("mchat.ambiguousField", { column: context.excel_column ?? "?" })
              : t("mchat.ambiguousColumn", { field: context.pending_target_field ?? "?" }),
          ambiguous: context,
        },
      ]);
      return;
    }

    if (resp.action === "unknown") {
      const suffix = resp.explanation ? ` ${resp.explanation}` : "";
      setMappingChat((c) => [...c, { from: "agent", text: `${t("mchat.notUnderstood")}${suffix}` }]);
      return;
    }

    if (resp.action === "pending_split" && resp.excel_column) {
      setMappingChatContext({
        last_excel_column: resp.excel_column,
        pending_split: true,
      });
      setMappingChat((c) => [
        ...c,
        { from: "agent", text: t("mchat.pendingSplit", { column: resp.excel_column! }) },
      ]);
      return;
    }

    setMappingDisambiguation(null);

    if (resp.action === "batch_reassign" && resp.batch_mappings?.length) {
      setMapping((prev) => {
        const next = { ...prev };
        for (const item of resp.batch_mappings ?? []) {
          next[item.excel_column] = item.target_field;
        }
        return next;
      });
      setMappingChat((c) => [
        ...c,
        { from: "agent", text: t("mchat.batchMapped", { count: resp.batch_mappings!.length }) },
      ]);
      return;
    }

    if (resp.action === "reassign" && resp.excel_column && resp.target_fields[0]) {
      const column = resp.excel_column;
      setMapping((prev) => ({ ...prev, [column]: resp.target_fields[0] }));
      const smartTag = resp.confidence !== undefined && resp.confidence >= 0.75 ? ` [${t("mchat.smartSuggestion")}]` : "";
      setMappingChat((c) => [
        ...c,
        { from: "agent", text: `${t("mchat.reassigned", { column, field: resp.target_fields[0] })}${smartTag}`, smart: resp.confidence !== undefined && resp.confidence >= 0.75 },
      ]);
      return;
    }

    if (resp.action === "split" && resp.excel_column) {
      const column = resp.excel_column;
      const rule: SplitRule = {
        fields: resp.target_fields,
        delimiter: resp.delimiter,
        positions: resp.positions,
        arabic_name_aware: !resp.delimiter || resp.delimiter === " ",
      };
      setMapping((prev) => ({ ...prev, [column]: rule }));
      const smartTag = resp.confidence !== undefined && resp.confidence >= 0.75 ? ` [${t("mchat.smartSuggestion")}]` : "";
      setMappingChat((c) => [
        ...c,
        { from: "agent", text: `${t("mchat.split", { column, fields: resp.target_fields.join(sep) })}${smartTag}`, smart: resp.confidence !== undefined && resp.confidence >= 0.75 },
      ]);
    }
  }

  async function handleDisambiguationChoice(choice: string, context: MappingDisambiguationContext) {
    if (!upload || !systemId || !table) return;
    setMappingChat((c) => [...c, { from: "user", text: choice }]);
    setMappingChatSending(true);
    try {
      const resp = await submitMappingEdit({
        command: choice,
        selected_choice: choice,
        disambiguation: context,
      });
      if (resp) applyMappingEditResponse(resp);
    } catch (e) {
      setMappingChat((c) => [...c, { from: "agent", text: e instanceof Error ? e.message : t("mchat.failed") }]);
    } finally {
      setMappingChatSending(false);
    }
  }

  async function handleMappingChatSend() {
    const command = mappingChatInput.trim();
    if (!command || !upload || !systemId || !table) return;

    setMappingChat((c) => [...c, { from: "user", text: command }]);
    setMappingChatInput("");
    setMappingChatSending(true);

    try {
      if (mappingDisambiguation) {
        const resp = await submitMappingEdit({
          command,
          selected_choice: command,
          disambiguation: mappingDisambiguation,
        });
        if (resp) applyMappingEditResponse(resp);
        return;
      }

      const resp = await submitMappingEdit({ command });
      if (resp) applyMappingEditResponse(resp);
    } catch (e) {
      setMappingChat((c) => [...c, { from: "agent", text: e instanceof Error ? e.message : t("mchat.failed") }]);
    } finally {
      setMappingChatSending(false);
    }
  }

  function handleSplitApply(excelColumn: string, rule: SplitRule) {
    setMapping((prev) => ({ ...prev, [excelColumn]: rule }));
    setSplitModalColumn(null);
  }

  function handleRemoveSplit(excelColumn: string) {
    setMapping((prev) => ({ ...prev, [excelColumn]: "" }));
  }

  function cleanupKey(rowIndex: number, field: string): string {
    return `${rowIndex}:${field}`;
  }

  function handleApproveCleanup(rowIndex: number, warning: QualityWarning) {
    const key = cleanupKey(rowIndex, warning.field);
    setApprovedCleanups((prev) => ({ ...prev, [key]: warning.suggested }));
    setIgnoredCleanups((prev) => {
      const next = new Set(prev);
      next.delete(key);
      return next;
    });
  }

  function handleIgnoreCleanup(rowIndex: number, field: string) {
    const key = cleanupKey(rowIndex, field);
    setIgnoredCleanups((prev) => new Set(prev).add(key));
    setApprovedCleanups((prev) => {
      const next = { ...prev };
      delete next[key];
      return next;
    });
  }

  function displayMappedFields(rowIndex: number, mapped: Record<string, string | null>): Record<string, string | null> {
    const result = { ...mapped };
    for (const [key, value] of Object.entries(approvedCleanups)) {
      const [idxStr, field] = key.split(":");
      if (Number(idxStr) === rowIndex) {
        result[field] = value;
      }
    }
    return result;
  }

  function previewFieldColumns(): FieldInfo[] {
    return preview?.target_fields ?? mappingResp?.target_fields ?? [];
  }

  function formatPreviewCell(value: string | null | undefined): string {
    if (value === null || value === undefined || String(value).trim() === "") return "—";
    return String(value);
  }

  function fieldWarning(row: PreviewRow, fieldName: string): QualityWarning | undefined {
    return (row.quality_warnings ?? []).find((w) => w.field === fieldName);
  }

  function previewRowClass(status: PreviewRow["status"], hasPendingWarnings: boolean): string {
    if (status === "duplicate") return "row-duplicate";
    if (status === "conflict" || status === "needs_decision") return "row-error";
    if (status === "merge") return "row-quality";
    if (status === "error") return "row-error";
    if (status === "quality_warning" || hasPendingWarnings) return "row-quality";
    return "";
  }

  async function handlePreview() {
    if (!upload || !systemId || !table) return;
    setPreviewing(true);
    setError(null);
    setApprovedCleanups({});
    setIgnoredCleanups(new Set());
    setExpandedQualityRows(new Set());
    setRowDecisions({});
    try {
      const sheet = upload.sheets[sheetIndex];
      const resp = await api.post<PreviewResponse>("/import/preview", {
        target_system_id: systemId,
        table,
        stored_path: upload.stored_path,
        sheet_name: sheet.name,
        sheet_index: sheetIndex,
        header_row: sheet.header_row,
        mapping,
        match_key_fields: matchKeyFields,
        name_match_fields: nameMatchFields,
      });
      setPreview(resp);
      setSelectedRows(new Set(resp.rows.filter((r) => isImportableStatus(r.status)).map((r) => r.row_index)));
      setChat((c) => [...c, { from: "agent", text: t("ei.previewReady", { count: resp.rows.length }) }]);
      window.setTimeout(() => previewRef.current?.scrollIntoView({ behavior: "smooth", block: "start" }), 0);
    } catch (e) {
      setError(e instanceof Error ? e.message : t("ei.previewFailed"));
    } finally {
      setPreviewing(false);
    }
  }

  function toggleRowSelected(rowIndex: number) {
    setSelectedRows((prev) => {
      const next = new Set(prev);
      if (next.has(rowIndex)) next.delete(rowIndex);
      else next.add(rowIndex);
      return next;
    });
  }

  function toggleSelectAll() {
    if (!preview) return;
    const importable = preview.rows.filter((r) => isImportableStatus(r.status)).map((r) => r.row_index);
    setSelectedRows((prev) => (prev.size === importable.length ? new Set() : new Set(importable)));
  }

  async function handleExecute() {
    if (!upload || !systemId || !table || !preview) return;

    const duplicateCount = preview.summary.duplicate ?? 0;
    const conflictCount = (preview.summary.conflict ?? 0) + (preview.summary.needs_decision ?? 0);
    const mergeCount = preview.summary.merge ?? 0;
    const importableSelected = preview.rows.filter(
      (r) => selectedRows.has(r.row_index) && isImportableStatus(r.status)
    );

    if (importableSelected.length === 0) {
      setError(t("ei.noRowsToImport"));
      return;
    }

    if (duplicateCount > 0 || conflictCount > 0 || mergeCount > 0) {
      const parts: string[] = [];
      if (duplicateCount > 0) parts.push(t("ei.executeDuplicateWarning", { count: duplicateCount }));
      if (conflictCount > 0) parts.push(t("ei.executeConflictWarning", { count: conflictCount }));
      if (mergeCount > 0) parts.push(t("ei.executeMergeNotice", { count: mergeCount }));
      parts.push(t("ei.executeProceedQuestion"));
      if (!window.confirm(parts.join("\n\n"))) return;
    }

    const system = systems.find((s) => s.id === systemId);
    const warning =
      system?.environment === "production"
        ? t("ei.executeWarningProduction")
        : t("ei.executeWarning");
    if (!window.confirm(warning)) return;

    setExecuting(true);
    setError(null);
    setResult(null);
    try {
      const sheet = upload.sheets[sheetIndex];
      const cleanupPayload = Object.entries(approvedCleanups).map(([key, value]) => {
        const [rowIndex, field] = key.split(":");
        return { row_index: Number(rowIndex), field, value };
      });
      const resp = await api.post<ExecuteResponse>("/import/execute", {
        target_system_id: systemId,
        table,
        stored_path: upload.stored_path,
        sheet_name: sheet.name,
        sheet_index: sheetIndex,
        header_row: sheet.header_row,
        mapping,
        match_key_fields: matchKeyFields,
        name_match_fields: nameMatchFields,
        confirm: true,
        selected_rows: [...selectedRows],
        approved_cleanups: cleanupPayload,
        row_decisions: Object.values(rowDecisions),
      });
      setResult(resp);
      const completionText = tMessage(resp, lang) || `${t("ei.importCompleted")}: ${resp.created} ${t("ei.newRowsSuffix")}`;
      setChat((c) => [...c, { from: "agent", text: completionText }]);
      window.setTimeout(() => resultRef.current?.scrollIntoView({ behavior: "smooth", block: "start" }), 0);
      window.alert(completionText);
    } catch (e) {
      setError(e instanceof Error ? e.message : t("ei.executeFailed"));
    } finally {
      setExecuting(false);
    }
  }

  const targetFieldNames = mappingResp?.target_fields.map((f) => f.name) ?? [];

  return (
    <div className="page">
      <div className="page-intro">
        <h1>{t("ei.pageTitle")}</h1>
        <p className="subtitle">{t("ei.pageSubtitle")}</p>
      </div>

      {error && <div className="alert error">{error}</div>}

      <div className="card form-grid">
        <label className="full-width">
          {t("ei.targetSystem")}
          <select value={systemId} onChange={(e) => setSystemId(e.target.value ? Number(e.target.value) : "")}>
            <option value="">{t("common.selectPlaceholder")}</option>
            {systems.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        </label>

        <div className="full-width">
          <span className="field-label">{t("ei.tableSelectionMode")}</span>
          <div className="mode-toggle" role="group" aria-label={t("ei.tableSelectionMode")}>
            <button
              type="button"
              className={tableMode === "auto" ? "active" : ""}
              onClick={() => handleTableModeChange("auto")}
            >
              {t("ei.tableModeAuto")}
            </button>
            <button
              type="button"
              className={tableMode === "manual" ? "active" : ""}
              onClick={() => handleTableModeChange("manual")}
            >
              {t("ei.tableModeManual")}
            </button>
          </div>
          <p className="field-hint">{tableMode === "auto" ? t("ei.tableModeAutoHint") : t("ei.tableModeManualHint")}</p>
        </div>

        {tableMode === "manual" ? (
          <label className="full-width">
            {t("ei.targetTable")}
            <select value={table} onChange={(e) => setTable(e.target.value)} disabled={!systemId}>
              <option value="">{t("common.selectPlaceholder")}</option>
              {tables.map((tbl) => (
                <option key={tbl} value={tbl}>
                  {tbl}
                </option>
              ))}
            </select>
          </label>
        ) : (
          table && (
            <label className="full-width">
              {t("ei.detectedTable")}
              <input type="text" readOnly value={table} />
            </label>
          )
        )}

        {tableMode === "auto" && upload && systemId && (
          <div className="full-width">
            <button type="button" onClick={handleRedetectTable} disabled={detectingTable}>
              {detectingTable ? (
                <>
                  <ButtonSpinner /> {t("ei.detectingTable")}
                </>
              ) : table ? (
                t("ei.redetectTable")
              ) : (
                t("ei.detectTable")
              )}
            </button>
          </div>
        )}
      </div>

      <div className="card upload-zone">
        <span className="upload-zone-label">{t("ei.uploadLabel")}</span>
        <p className="upload-zone-hint">{t("ei.uploadHint")}</p>
        <input ref={inputRef} type="file" accept=".xlsx,.xls,.csv" onChange={handleFileChange} disabled={uploading} />
        {uploading && <p>{t("ei.analyzing")}</p>}
      </div>

      <div className="chat-panel">
        {chat.map((entry, i) => (
          <div key={i} className={`chat-message ${entry.from}`}>
            {entry.text}
          </div>
        ))}
        {detectingTable && <div className="chat-message agent">{t("ei.detectingTable")}</div>}
      </div>

      {upload && systemId && (
        <div className="card import-actions">
          <h2 className="import-actions-title">{t("ei.nextStep")}</h2>
          {table ? (
            <p className="import-actions-table">
              {t("ei.selectedTableLabel")}: <strong>{table}</strong>
            </p>
          ) : (
            <p className="field-hint">{t("ei.pickTableFirst")}</p>
          )}

          {tableSuggestions && tableSuggestions.suggestions.length > 0 && (
              <table className="data-table table-suggestions" style={{ marginTop: 12 }}>
                <thead>
                  <tr>
                    <th>{t("ei.targetTable")}</th>
                    <th>{t("ei.tableDescription")}</th>
                    <th>{t("ei.confidenceLabel")}</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  {tableSuggestions.suggestions.map((s) => (
                    <tr key={s.table} className={table === s.table ? "import-actions-row-selected" : undefined}>
                      <td>{s.table}</td>
                      <td className="table-suggestion-desc">{s.description ?? "—"}</td>
                      <td>
                        {t("ei.matchedOf", { matched: s.matched_columns, total: s.total_columns })} (
                        {Math.round(s.score * 100)}%)
                      </td>
                      <td>
                        <button className="link-button" onClick={() => handleUseTable(s.table)}>
                          {table === s.table ? t("ei.selectedTableLabel") : t("ei.useThisTable")}
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}

          <div className="import-actions-buttons">
            {!mappingResp && (
              <button onClick={handleProposeMapping} disabled={proposing || !table}>
                {proposing ? (
                  <>
                    <ButtonSpinner /> {t("common.loading")}
                  </>
                ) : (
                  t("ei.suggestMapping")
                )}
              </button>
            )}
            {!table && !detectingTable && (
              <span className="field-hint">{t("ei.suggestMappingDisabled")}</span>
            )}
          </div>
        </div>
      )}

      {mappingResp && (
        <div className="card" style={{ marginTop: 16 }}>
          <h2>{t("ei.columnMapping")}</h2>
          <table className="data-table">
            <thead>
              <tr>
                <th>{t("ei.excelColumn")}</th>
                <th>{t("ei.targetField")}</th>
                <th>{t("ei.confidenceLabel")}</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {mappingResp.mappings.map((m) => {
                const value = mapping[m.excel_column];
                const split = isSplitRule(value) ? value : null;
                return (
                  <tr key={m.excel_column}>
                    <td>{m.excel_column}</td>
                    <td>
                      {split ? (
                        <div style={{ display: "flex", flexWrap: "wrap", gap: 4 }}>
                          {split.fields.map((f) => (
                            <span key={f} className="badge badge-smart">
                              {f}
                            </span>
                          ))}
                        </div>
                      ) : (
                        <select
                          value={typeof value === "string" ? value : ""}
                          onChange={(e) =>
                            setMapping((prev) => ({ ...prev, [m.excel_column]: e.target.value }))
                          }
                        >
                          <option value="">{t("ei.noMapping")}</option>
                          {targetFieldNames.map((f) => (
                            <option key={f} value={f}>
                              {f}
                            </option>
                          ))}
                        </select>
                      )}
                    </td>
                    <td>
                      <span className={`badge ${confidenceBadgeClass(m.confidence)}`}>
                        {Math.round(m.confidence * 100)}%
                      </span>
                    </td>
                    <td>
                      {split ? (
                        <>
                          <button className="link-button" onClick={() => setSplitModalColumn(m.excel_column)}>
                            {t("split.edit")}
                          </button>{" "}
                          <button className="link-button" onClick={() => handleRemoveSplit(m.excel_column)}>
                            {t("split.remove")}
                          </button>
                        </>
                      ) : (
                        <button className="link-button" onClick={() => setSplitModalColumn(m.excel_column)}>
                          {t("split.splitButton")}
                        </button>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>

          <div className="card" style={{ marginTop: 16, marginBottom: 0 }}>
            <h3 style={{ marginTop: 0 }}>{t("ei.matchKeysTitle")}</h3>
            <p className="field-hint">{t("ei.matchKeysHint")}</p>
            <div className="form-grid">
              <div className="full-width">
                <span className="field-label">{t("ei.matchKeyFieldsLabel")}</span>
                <div style={{ display: "flex", flexWrap: "wrap", gap: 10, marginTop: 4 }}>
                  {targetFieldNames.map((f) => (
                    <label key={f} style={{ display: "inline-flex", alignItems: "center", gap: 4, fontWeight: "normal" }}>
                      <input
                        type="checkbox"
                        checked={matchKeyFields.includes(f)}
                        onChange={(e) =>
                          setMatchKeyFields((prev) => (e.target.checked ? [...prev, f] : prev.filter((x) => x !== f)))
                        }
                      />
                      {f}
                    </label>
                  ))}
                </div>
              </div>
              <div className="full-width">
                <span className="field-label">{t("ei.nameMatchFieldsLabel")}</span>
                <div style={{ display: "flex", flexWrap: "wrap", gap: 10, marginTop: 4 }}>
                  {targetFieldNames.map((f) => (
                    <label key={f} style={{ display: "inline-flex", alignItems: "center", gap: 4, fontWeight: "normal" }}>
                      <input
                        type="checkbox"
                        checked={nameMatchFields.includes(f)}
                        onChange={(e) =>
                          setNameMatchFields((prev) => (e.target.checked ? [...prev, f] : prev.filter((x) => x !== f)))
                        }
                      />
                      {f}
                    </label>
                  ))}
                </div>
              </div>
            </div>
          </div>

          <div className="chat-panel" style={{ marginTop: 16 }}>
            <strong>{t("mchat.title")}</strong>
            <p className="subtitle">{t("mchat.hint")}</p>
            {mappingChat.map((entry, i) => (
              <div key={i}>
                <div className={`chat-message ${entry.from}`}>
                  {entry.smart && (
                    <span className="badge badge-smart" style={{ marginInlineEnd: 6 }}>
                      {t("mchat.smartSuggestion")}
                    </span>
                  )}
                  {entry.text}
                </div>
                {entry.applySplit && (
                  <button
                    type="button"
                    className="link-button"
                    style={{ marginTop: 4 }}
                    onClick={() => applySplitSuggestion(entry.applySplit!)}
                  >
                    {t("mchat.applySplit")}
                  </button>
                )}
                {entry.ambiguous && entry.ambiguous.choices.length >= 2 && (
                  <div className="mapping-disambiguation" style={{ marginTop: 8, display: "flex", flexWrap: "wrap", gap: 8 }}>
                    {entry.ambiguous.choices.map((choice) => (
                      <button
                        key={choice}
                        type="button"
                        className="chip-button"
                        disabled={mappingChatSending}
                        onClick={() => handleDisambiguationChoice(choice, entry.ambiguous!)}
                      >
                        {choice}
                      </button>
                    ))}
                  </div>
                )}
              </div>
            ))}
            {mappingChatSending && <div className="chat-message agent">{t("mchat.thinking")}</div>}
          </div>
          <div className="form-grid" style={{ marginTop: 8 }}>
            <label className="full-width">
              <input
                value={mappingChatInput}
                onChange={(e) => setMappingChatInput(e.target.value)}
                onKeyDown={(e) => e.key === "Enter" && handleMappingChatSend()}
                placeholder={t("mchat.placeholder")}
                disabled={mappingChatSending}
              />
            </label>
            <button onClick={handleMappingChatSend} disabled={mappingChatSending || !mappingChatInput.trim()} className="full-width">
              {mappingChatSending ? (
                <>
                  <ButtonSpinner /> {t("common.loading")}
                </>
              ) : (
                t("mchat.send")
              )}
            </button>
          </div>

          <button onClick={handlePreview} disabled={previewing} style={{ marginTop: 12 }}>
            {previewing ? (
              <>
                <ButtonSpinner /> {t("common.loading")}
              </>
            ) : (
              t("ei.preview")
            )}
          </button>
        </div>
      )}

      {splitModalColumn && upload && (
        <SplitColumnModal
          excelColumn={splitModalColumn}
          columnIndex={upload.sheets[sheetIndex].headers.indexOf(splitModalColumn)}
          targetFieldNames={targetFieldNames}
          sampleRows={upload.sheets[sheetIndex].sample_rows}
          existingRule={isSplitRule(mapping[splitModalColumn]) ? (mapping[splitModalColumn] as SplitRule) : undefined}
          onApply={(rule) => handleSplitApply(splitModalColumn, rule)}
          onClose={() => setSplitModalColumn(null)}
        />
      )}

      {preview && (
        <div ref={previewRef} className="card" style={{ marginTop: 16 }}>
          <h2>{t("ei.previewTitle")}</h2>
          <div className="import-actions-buttons" style={{ marginBottom: 8 }}>
            <span className="badge badge-confidence-high">
              {t("ei.summaryNew")}: {preview.summary.new}
            </span>
            <span className="badge badge-confidence-high">
              {t("ei.summaryMerge")}: {preview.summary.merge ?? 0}
            </span>
            <span className="badge badge-confidence-low">
              {t("ei.summaryNeedsDecision")}: {(preview.summary.conflict ?? 0) + (preview.summary.needs_decision ?? 0)}
            </span>
            <span className="badge badge-confidence-medium">
              {t("ei.summaryNoChange")}: {preview.summary.duplicate}
            </span>
          </div>
          <p>
            {t("ei.newLabel")}: <strong>{preview.summary.new}</strong> — {t("ei.duplicateLabel")}:{" "}
            <strong>{preview.summary.duplicate}</strong> — {t("ei.errorLabel")}:{" "}
            <strong>{preview.summary.error}</strong>
            {(preview.summary.merge ?? 0) > 0 && (
              <>
                {" "}
                — {t("ei.mergeLabel")}: <strong>{preview.summary.merge}</strong>
              </>
            )}
            {(preview.summary.conflict ?? 0) > 0 && (
              <>
                {" "}
                — {t("ei.conflictLabel")}: <strong>{preview.summary.conflict}</strong>
              </>
            )}
            {(preview.summary.needs_decision ?? 0) > 0 && (
              <>
                {" "}
                — {t("ei.needsDecisionLabel")}: <strong>{preview.summary.needs_decision}</strong>
              </>
            )}
            {(preview.summary.quality_warning ?? 0) > 0 && (
              <>
                {" "}
                — {t("ei.qualityWarningLabel")}: <strong>{preview.summary.quality_warning}</strong>
              </>
            )}
          </p>
          <div style={{ marginBottom: 8 }}>
            <button className="link-button" onClick={toggleSelectAll}>
              {selectedRows.size === preview.rows.filter((r) => isImportableStatus(r.status)).length
                ? t("ei.deselectAll")
                : t("ei.selectAll")}
            </button>
          </div>

          {(() => {
            const columns = previewFieldColumns();
            const gridColSpan = columns.length + 3;
            return (
              <>
                <div className="preview-grid-wrap">
                  <table className="preview-grid">
                    <thead>
                      <tr>
                        <th className="preview-sticky preview-sticky-check"></th>
                        <th className="preview-sticky preview-sticky-index">#</th>
                        <th className="preview-sticky preview-sticky-status">{t("common.status")}</th>
                        {columns.map((field) => (
                          <th
                            key={field.name}
                            title={field.type}
                            className={!field.nullable ? "preview-field-required" : undefined}
                          >
                            {field.name}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {preview.rows.map((r) => {
                        const displayedFields = displayMappedFields(r.row_index, r.mapped_fields);
                        const warnings = r.quality_warnings ?? [];
                        const hasPendingWarnings = warnings.some(
                          (w) =>
                            !ignoredCleanups.has(cleanupKey(r.row_index, w.field)) &&
                            !approvedCleanups[cleanupKey(r.row_index, w.field)]
                        );
                        return (
                          <Fragment key={r.row_index}>
                            <tr key={r.row_index} className={previewRowClass(r.status, hasPendingWarnings)}>
                              <td className="preview-sticky preview-sticky-check">
                                <input
                                  type="checkbox"
                                  checked={selectedRows.has(r.row_index)}
                                  disabled={!isImportableStatus(r.status)}
                                  onChange={() => toggleRowSelected(r.row_index)}
                                />
                              </td>
                              <td className="preview-sticky preview-sticky-index">{r.row_index + 1}</td>
                              <td className="preview-sticky preview-sticky-status">
                                {r.status === "new" && !hasPendingWarnings && (
                                  <span className="badge badge-confidence-high">{t("ei.newLabel")}</span>
                                )}
                                {r.status === "quality_warning" && (
                                  <span className="badge badge-verify">{t("ei.qualityWarningLabel")}</span>
                                )}
                                {r.status === "merge" && (
                                  <>
                                    <span className="badge badge-confidence-high">{t("ei.mergeLabel")}</span>
                                    {Object.keys(r.update_fields ?? {}).length > 0 && (
                                      <div style={{ fontSize: 11, color: "var(--text-secondary)", marginTop: 2 }}>
                                        {t("ei.willCompleteFields", { fields: Object.keys(r.update_fields ?? {}).join(sep) })}
                                      </div>
                                    )}
                                  </>
                                )}
                                {r.status === "duplicate" && (
                                  <span className="badge badge-confidence-medium">{t("ei.duplicateLabel")}</span>
                                )}
                                {r.status === "conflict" && (
                                  <span className="badge badge-confidence-low">{t("ei.conflictLabel")}</span>
                                )}
                                {r.status === "needs_decision" && (
                                  <span className="badge badge-confidence-low">{t("ei.needsDecisionLabel")}</span>
                                )}
                                {r.status === "error" && (
                                  <span className="badge badge-confidence-low">{t("ei.errorLabel")}</span>
                                )}
                              </td>
                              {columns.map((field) => {
                                const rawValue = displayedFields[field.name];
                                const warning = fieldWarning(r, field.name);
                                const key = cleanupKey(r.row_index, field.name);
                                const approved = approvedCleanups[key];
                                const ignored = ignoredCleanups.has(key);
                                const hasOpenWarning = warning && !approved && !ignored;
                                const cellValue = approved ?? rawValue;
                                const isEmpty = cellValue === null || cellValue === undefined || String(cellValue).trim() === "";
                                return (
                                  <td
                                    key={field.name}
                                    title={formatPreviewCell(cellValue)}
                                    className={`${isEmpty ? "preview-cell-empty" : ""} ${hasOpenWarning ? "preview-cell-warn" : ""}`.trim()}
                                  >
                                    {formatPreviewCell(cellValue)}
                                  </td>
                                );
                              })}
                            </tr>
                            {warnings.length > 0 && (
                              <tr key={`${r.row_index}-quality`} className="preview-quality-row">
                                <td colSpan={gridColSpan}>
                                  <details
                                    className="quality-warning-panel"
                                    open={expandedQualityRows.has(r.row_index)}
                                    onToggle={(e) => {
                                      const open = (e.target as HTMLDetailsElement).open;
                                      setExpandedQualityRows((prev) => {
                                        const next = new Set(prev);
                                        if (open) next.add(r.row_index);
                                        else next.delete(r.row_index);
                                        return next;
                                      });
                                    }}
                                  >
                                    <summary>
                                      <span className="badge badge-verify">{t("ei.qualityWarningLabel")}</span>{" "}
                                      {t("ei.qualityWarningTitle")} ({warnings.length})
                                      {r.status === "duplicate" && r.existing_summary
                                        ? ` — ${t("ei.existingRecordLabel")}: ${r.existing_summary}`
                                        : ""}
                                      {r.status === "error"
                                        ? ` — ${r.errors
                                            .map((raw, i) =>
                                              translateServer(raw, r.error_keys?.[i]?.key, r.error_keys?.[i]?.params, lang)
                                            )
                                            .join(", ")}`
                                        : ""}
                                    </summary>
                                    <ul style={{ margin: "8px 0 0", paddingInlineStart: 18 }}>
                                      {warnings.map((w) => {
                                        const warnKey = cleanupKey(r.row_index, w.field);
                                        const warnApproved = approvedCleanups[warnKey];
                                        const warnIgnored = ignoredCleanups.has(warnKey);
                                        return (
                                          <li key={w.field} style={{ marginBottom: 8 }}>
                                            <strong>{w.field}</strong>: "{w.original}"
                                            <br />
                                            {w.issues.map((issue) => t(`ei.qualityIssue.${issue}`)).join(sep)} —{" "}
                                            {t("ei.qualitySuggested")}: "{w.suggested}"
                                            <div style={{ marginTop: 4, display: "flex", gap: 8 }}>
                                              {!warnApproved && !warnIgnored && (
                                                <>
                                                  <button
                                                    type="button"
                                                    className="link-button"
                                                    onClick={() => handleApproveCleanup(r.row_index, w)}
                                                  >
                                                    {t("ei.applyCleanup")}
                                                  </button>
                                                  <button
                                                    type="button"
                                                    className="link-button"
                                                    onClick={() => handleIgnoreCleanup(r.row_index, w.field)}
                                                  >
                                                    {t("ei.ignoreCleanup")}
                                                  </button>
                                                </>
                                              )}
                                              {warnApproved && (
                                                <span className="badge badge-confidence-high">{t("ei.cleanupApplied")}</span>
                                              )}
                                              {warnIgnored && (
                                                <span className="badge badge-confidence-medium">{t("ei.cleanupIgnored")}</span>
                                              )}
                                            </div>
                                          </li>
                                        );
                                      })}
                                    </ul>
                                  </details>
                                </td>
                              </tr>
                            )}
                            {warnings.length === 0 && r.status === "duplicate" && r.existing_summary && (
                              <tr key={`${r.row_index}-dup`} className="preview-quality-row">
                                <td colSpan={gridColSpan}>
                                  {t("ei.existingRecordLabel")}: {r.existing_summary}
                                </td>
                              </tr>
                            )}
                            {warnings.length === 0 && r.status === "error" && (
                              <tr key={`${r.row_index}-err`} className="preview-quality-row">
                                <td colSpan={gridColSpan}>
                                  {r.errors
                                    .map((raw, i) =>
                                      translateServer(raw, r.error_keys?.[i]?.key, r.error_keys?.[i]?.params, lang)
                                    )
                                    .join(", ")}
                                </td>
                              </tr>
                            )}
                            {isDecisionStatus(r.status) && (
                              <tr key={`${r.row_index}-decision`} className="preview-quality-row">
                                <td colSpan={gridColSpan}>
                                  {r.existing_summary && <div style={{ marginBottom: 6 }}>{r.existing_summary}</div>}
                                  {(r.match_candidates ?? []).length > 1 && (
                                    <div style={{ marginBottom: 6 }}>
                                      {t("ei.matchedCandidatesCount", { count: (r.match_candidates ?? []).length })}
                                    </div>
                                  )}
                                  <div style={{ display: "flex", flexWrap: "wrap", gap: 12, alignItems: "center" }}>
                                    <label style={{ display: "inline-flex", alignItems: "center", gap: 4, fontWeight: "normal" }}>
                                      <input
                                        type="radio"
                                        name={`decision-${r.row_index}`}
                                        checked={(rowDecisions[r.row_index]?.action ?? "skip") === "skip"}
                                        onChange={() =>
                                          setRowDecisions((prev) => ({
                                            ...prev,
                                            [r.row_index]: { row_index: r.row_index, action: "skip" },
                                          }))
                                        }
                                      />
                                      {t("ei.decisionSkip")}
                                    </label>
                                    <label style={{ display: "inline-flex", alignItems: "center", gap: 4, fontWeight: "normal" }}>
                                      <input
                                        type="radio"
                                        name={`decision-${r.row_index}`}
                                        checked={rowDecisions[r.row_index]?.action === "create_new"}
                                        onChange={() =>
                                          setRowDecisions((prev) => ({
                                            ...prev,
                                            [r.row_index]: { row_index: r.row_index, action: "create_new" },
                                          }))
                                        }
                                      />
                                      {t("ei.decisionCreateNew")}
                                    </label>
                                    {(r.match_candidates ?? []).map((c, ci) => {
                                      const current = rowDecisions[r.row_index];
                                      const checked =
                                        current?.action === "merge" &&
                                        JSON.stringify(current.merge_target) === JSON.stringify(c.match_key);
                                      return (
                                        <label
                                          key={ci}
                                          style={{ display: "inline-flex", alignItems: "center", gap: 4, fontWeight: "normal" }}
                                        >
                                          <input
                                            type="radio"
                                            name={`decision-${r.row_index}`}
                                            checked={checked}
                                            onChange={() =>
                                              setRowDecisions((prev) => ({
                                                ...prev,
                                                [r.row_index]: {
                                                  row_index: r.row_index,
                                                  action: "merge",
                                                  merge_target: c.match_key,
                                                },
                                              }))
                                            }
                                          />
                                          {t("ei.decisionMergePrefix")} {candidateLabel(c)}
                                        </label>
                                      );
                                    })}
                                  </div>
                                </td>
                              </tr>
                            )}
                          </Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
                <p className="preview-grid-caption">
                  {t("ei.previewRowCount", { count: preview.rows.length })}
                  {columns.length > 0 && ` — ${t("ei.previewColumnCount", { count: columns.length })}`}
                </p>
              </>
            );
          })()}

          {(preview.summary.duplicate ?? 0) > 0 && (
            <div className="alert warn" style={{ marginTop: 12 }}>
              {t("ei.previewDuplicateNotice", { count: preview.summary.duplicate })}
            </div>
          )}
          {(preview.summary.merge ?? 0) > 0 && (
            <div className="alert success" style={{ marginTop: 12 }}>
              {t("ei.previewMergeNotice", { count: preview.summary.merge ?? 0 })}
            </div>
          )}
          {(preview.summary.conflict ?? 0) > 0 && (
            <div className="alert error" style={{ marginTop: 12 }}>
              {t("ei.previewConflictNotice", { count: preview.summary.conflict ?? 0 })}
            </div>
          )}

          <div style={{ display: "flex", gap: 8, marginTop: 12 }}>
            <button onClick={handleExecute} disabled={executing || selectedRows.size === 0}>
              {executing ? (
                <>
                  <ButtonSpinner /> {t("common.loading")}
                </>
              ) : (
                t("ei.selectedOf", {
                  selected: selectedRows.size,
                  total: preview.rows.filter((r) => isImportableStatus(r.status)).length,
                })
              )}
            </button>
            <button className="button-secondary" onClick={() => setPreview(null)} disabled={executing}>
              {t("common.cancel")}
            </button>
          </div>
        </div>
      )}

      {result && (
        <div ref={resultRef} className="card import-result" style={{ marginTop: 16 }}>
          <h2>{t("ei.importResultTitle")}</h2>
          <div className="alert success">
            <strong>{t("ei.importCompleted")}</strong> — {t("ei.importSuccessDetail")}
            <br />
            {tMessage(result, lang) ||
              `${t("ei.createdPrefix")} ${result.created} ${t("ei.newRecordsSuffix")} ${t("ei.skippedPrefix")} ${result.skipped_duplicates} ${t("ei.duplicateRecordsSuffix")}`}
          </div>
          {result.errors.length > 0 && (
            <ul>
              {result.errors.map((e, i) => (
                <li key={i}>
                  {t("ei.rowLabel")} {e.row_index + 1}: {e.message}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
