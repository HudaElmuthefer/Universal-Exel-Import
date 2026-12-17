export interface TargetConnection {
  id: number;
  database_type: string | null;
  host: string | null;
  port: number | null;
  database_name: string | null;
  schema_name: string | null;
  username: string | null;
  ssl_enabled: boolean;
  ssh_tunnel_enabled: boolean;
  connection_timeout: number;
  read_timeout: number;
  write_timeout: number;
}

export interface ConnectorCapability {
  id: number;
  capabilities: {
    read: boolean;
    insert: boolean;
    update: boolean;
    transactions: boolean;
    schema_discovery: boolean;
    rollback_support: boolean;
  };
  checked_at: string;
}

export interface TargetSystem {
  id: number;
  name: string;
  code: string;
  description: string | null;
  environment: "development" | "testing" | "production";
  connection_mode: "rest_api" | "graphql_api" | "direct_database" | "custom_connector";
  is_active: boolean;
  connection: TargetConnection | null;
  capability: ConnectorCapability | null;
}

export interface FieldInfo {
  name: string;
  type: string;
  nullable: boolean;
  default: unknown;
}

export interface ForeignKeyInfo {
  column: string;
  references_table: string;
  references_column: string;
}

export interface IndexInfo {
  name: string;
  columns: string[];
  unique: boolean;
}

export interface DiscoveryResult {
  type: string;
  confidence: number;
  prefill: Record<string, unknown>;
  explanation: string;
  explanation_key?: string | null;
  explanation_params?: Record<string, string | number> | null;
  files_found?: string[];
}

export interface FilesystemEntry {
  name: string;
  path: string;
  is_dir: boolean;
  is_db_file: boolean;
  size_bytes?: number | null;
  modified_at?: string | null;
  extension?: string | null;
}

export interface QuickAccessLocation {
  id: string;
  name: string;
  path: string;
}

export interface FilesystemListing {
  path: string | null;
  parent: string | null;
  entries: FilesystemEntry[];
  quick_access?: QuickAccessLocation[];
  error?: string;
  error_key?: string | null;
}

export interface TableSummary {
  name: string;
  description: string;
  description_key?: string | null;
  description_params?: Record<string, string | number> | null;
  field_count: number;
}

export interface TableDetail {
  table: string;
  fields: FieldInfo[];
  primary_keys: string[];
  foreign_keys: ForeignKeyInfo[];
  indexes: IndexInfo[];
}

export interface SheetInfo {
  name: string;
  row_count: number;
  column_count: number;
  header_row: number;
  headers: string[];
  sample_rows: string[][];
}

export interface UploadResponse {
  file_name: string;
  stored_path: string;
  sheets: SheetInfo[];
  message: string;
  message_key?: string | null;
  message_params?: Record<string, string | number> | null;
}

export interface TableSuggestion {
  table: string;
  score: number;
  matched_columns: number;
  total_columns: number;
  description?: string;
  row_count?: number | null;
  field_count?: number;
}

export interface SuggestTableResponse {
  suggestions: TableSuggestion[];
  best_table: string | null;
  source: "ai" | "deterministic";
  ai_status?: "used" | "failed" | "unavailable";
}

export interface ColumnMapping {
  excel_column: string;
  target_field: string | null;
  confidence: number;
  reason: string;
  transformation: string | null;
}

export interface SplitSuggestion {
  excel_column: string;
  target_fields: string[];
  delimiter?: string | null;
  confidence: number;
  reason: string;
  arabic_name_aware?: boolean;
}

export interface ProposeMappingResponse {
  mappings: ColumnMapping[];
  split_suggestions?: SplitSuggestion[];
  target_fields: FieldInfo[];
  primary_keys: string[];
  source: "ai" | "deterministic";
  ai_status?: "used" | "failed" | "unavailable";
  ai_failure_reason?: "quota" | "timeout" | "unavailable" | "error" | null;
}

export interface SplitRule {
  fields: string[];
  delimiter?: string | null;
  positions?: number[] | null;
  /** When true (default), "عبد" merges with the next name part on space split */
  arabic_name_aware?: boolean;
}

export type MappingValue = string | SplitRule;

export function isSplitRule(value: MappingValue | undefined): value is SplitRule {
  return typeof value === "object" && value !== null;
}

export interface MappingEditResponse {
  action: "reassign" | "split" | "batch_reassign" | "ambiguous" | "pending_split" | "unknown" | "unavailable";
  excel_column: string | null;
  target_fields: string[];
  delimiter: string | null;
  positions: number[] | null;
  explanation?: string | null;
  confidence?: number;
  source?: "ai" | "deterministic";
  ambiguous_kind?: "target_field" | "excel_column";
  choices?: string[];
  pending_target_field?: string | null;
  context_update?: MappingChatContext | null;
  batch_mappings?: Array<{
    excel_column: string;
    target_field: string;
    confidence: number;
    reason?: string;
  }>;
}

export interface MappingChatContext {
  last_excel_column: string | null;
  pending_split: boolean;
}

export interface MappingDisambiguationContext {
  excel_column: string | null;
  ambiguous_kind: "target_field" | "excel_column";
  choices: string[];
  pending_target_field?: string | null;
}

export interface QualityWarning {
  field: string;
  original: string;
  suggested: string;
  issues: string[];
}

/** One existing record a 'conflict'/'needs_decision' row could be completed onto. */
export interface MatchCandidate {
  match_key: Record<string, string>;
  existing_fields: Record<string, unknown> | null;
}

export interface PreviewRow {
  row_index: number;
  source_row: Record<string, string>;
  mapped_fields: Record<string, string | null>;
  status: "new" | "duplicate" | "error" | "quality_warning" | "merge" | "conflict" | "needs_decision";
  errors: string[];
  error_keys?: { key: string; params: Record<string, string | number> }[];
  existing_summary?: string | null;
  quality_warnings?: QualityWarning[];
  lookup_columns?: Record<string, string>;
  update_fields?: Record<string, string>;
  matched_by?: "match_key" | "identifier" | "name" | null;
  match_candidates?: MatchCandidate[];
}

export interface PreviewResponse {
  rows: PreviewRow[];
  summary: {
    new: number;
    duplicate: number;
    error: number;
    quality_warning?: number;
    merge?: number;
    conflict?: number;
    needs_decision?: number;
  };
  primary_keys: string[];
  target_fields?: FieldInfo[];
}

/** A per-row choice for a 'conflict'/'needs_decision' row at execute time. */
export interface RowDecision {
  row_index: number;
  action: "skip" | "create_new" | "merge";
  merge_target?: Record<string, string>;
}

export interface ExecuteResponse {
  created: number;
  updated?: number;
  failed: number;
  skipped_duplicates: number;
  skipped_conflicts?: number;
  skipped_unselected: number;
  errors: { row_index: number; message: string }[];
  message?: string;
  message_key?: string | null;
  message_params?: Record<string, string | number> | null;
}

export interface GeminiKeyStatus {
  configured: boolean;
}

export interface AskDataResponse {
  table: string | null;
  rows: Record<string, unknown>[];
  result_count: number;
  /** Natural-language answer grounded in the selected database result. */
  answer?: string | null;
  answer_key?: string | null;
  answer_params?: Record<string, string | number>;
  failure_reason?:
    | "gemini_empty_response"
    | "no_table_identified"
    | "table_not_in_schema"
    | "api_key_missing"
    | "quota"
    | "timeout"
    | "unavailable"
    | "network"
    | "ssl_certificate"
    | "api_key_invalid"
    | "model_not_found"
    | "bad_request"
    | "invalid_response"
    | "backend_error"
    | "error"
    | null;
  available_tables?: string[];
  gemini_error?: string | null;
  source?: "ai" | "deterministic" | "database" | "database+gemini";
}
