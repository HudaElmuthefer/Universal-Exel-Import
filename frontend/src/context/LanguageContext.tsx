import { createContext, useContext, useEffect, useState, type ReactNode } from "react";

export type Lang = "ar" | "en";

export interface KeyedMessage {
  message?: string | null;
  message_key?: string | null;
  message_params?: Record<string, string | number> | null;
}

export interface KeyedExplanation {
  explanation?: string | null;
  explanation_key?: string | null;
  explanation_params?: Record<string, string | number> | null;
}

export interface TableDescriptionPayload {
  description?: string | null;
  description_key?: string | null;
  description_params?: Record<string, string | number> | null;
}

// English templates for server-generated (backend) messages, keyed by the
// stable `message_key`/`explanation_key` every relevant API response now
// carries alongside its Arabic `message`/`explanation`. Arabic stays the
// backend's own text (untouched, always correct); English is generated
// here by interpolating `{param}` placeholders. Falls back to the raw
// Arabic text if a key has no entry, so nothing ever renders blank.
const SERVER_DICTIONARY: Record<string, string> = {
  "auth.invalid_credentials": "Invalid login credentials",
  "auth.account_disabled": "This account has been disabled",
  "auth.logout_success": "Logged out successfully",

  "connection.test_success": "Connection successful",
  "connection.unsupported_mode":
    'Connection testing is currently only available for "Direct Database" mode (REST/GraphQL API support coming in a later phase)',
  "connection.no_saved_data": "No saved connection data for this system",

  "excel.no_sheets_found": "Could not read any sheet inside the file {fileName}.",
  "excel.upload_summary":
    'Read file "{fileName}": found {sheetCount} sheet(s), the first sheet "{firstSheetName}" has {rowCount} rows and {columnCount} columns (header in row {headerRow}, {headerCount} named columns). Choose the target system — the table can be picked automatically or manually.',

  "import.rollback_failed": "Import failed and was fully rolled back: {error}",
  "import.required_field_empty": "Required field '{field}' is empty",
  "import.completed":
    "Import completed: {created} new record(s), {updated} complemented, {skipped_duplicates} exact duplicate(s) skipped, {skipped_conflicts} conflict(s), {skipped_unselected} unselected, {failed} failed.",

  "targetSystem.database_type_required": 'Database type is required in "Direct Database" mode',

  "common.deleted": "Deleted",

  "connector.type_not_supported": "No connector is currently enabled for database type: {type} (coming in a later phase)",

  "filesystem.path_not_found": "Path not found or is not a folder",

  "discovery.path_not_found": "Path not found: {path}",
  "discovery.sqlite_header_verified": "Verified actual SQLite header bytes.",
  "discovery.sqlite_extension_mismatch": "Extension suggests SQLite, but the internal header doesn't match.",
  "discovery.unknown_extension": "File extension ({ext}) is not recognized as a direct database.",
  "discovery.env_file_found":
    "Found a .env file that explicitly specifies the database type. (Password was not extracted automatically for security reasons, please enter it manually)",
  "discovery.appsettings_found": "Found appsettings.json containing a connection string.",
  "discovery.laravel_config_inferred":
    "Type inferred from Laravel's default configuration (config/database.php).",
  "discovery.nothing_found": "No configuration file or known database was found inside this folder.",
  "discovery.sqlite_in_program_folder": "Found a SQLite file in the program folder.",
  "discovery.appsettings_sqlite_found": "Extracted SQLite path from appsettings.json.",
  "discovery.sqlite_found_recursive": "Discovered a SQLite database inside the folder: {relative}",
  "discovery.url_unreachable": "Could not reach the URL: {error}",
  "discovery.server_error_status": "The server responded with an error ({status}).",
  "discovery.api_endpoint_found": "Found a public API discovery endpoint at {path}.",
  "discovery.no_import_interface_configured":
    "Website reachable, but no authorized data-import interface has been configured.",

  "schema.table.users": "User accounts and login credentials",
  "schema.table.settings": "General system settings",
  "schema.table.contracted_employees": "Contracted employee records",
  "schema.table.employees": "Employee records",
  "schema.table.application_info": "Application and version information",
  "schema.table.departments": "Departments and organizational units",
  "schema.table.jobs": "Jobs and positions",
  "schema.table.job_titles": "Job titles",
  "schema.table.salaries": "Salaries and compensation",
  "schema.table.payroll": "Payroll records",
  "schema.table.attendance": "Attendance records",
  "schema.table.customers": "Customer records",
  "schema.table.products": "Products and services",
  "schema.table.orders": "Orders and sales",
  "schema.table.invoices": "Invoices",
  "schema.table.audit_log": "Audit and activity log",
  "schema.table.history": "Historical change log",
  "schema.table.leaves": "Leave and absence records",
  "schema.table.persons": "Person records",
  "schema.table.contracts": "Contracts",
  "schema.table.accounts": "Accounts",
  "schema.table.banking": "Banking data",
  "schema.table.generic": "Data table: {table}",
};

function interpolate(template: string, params?: Record<string, string | number> | null): string {
  return template.replace(/\{(\w+)\}/g, (_, key) => String(params?.[key] ?? ""));
}

export function translateServer(
  text: string | null | undefined,
  key: string | null | undefined,
  params: Record<string, string | number> | null | undefined,
  lang: Lang
): string {
  if (!text && !key) return "";
  let template = text ?? "";
  if (lang === "en" && key) {
    const en = SERVER_DICTIONARY[key];
    if (en) template = en;
  }
  if (params && Object.keys(params).length > 0) {
    template = interpolate(template, params);
  }
  return template;
}

export function tMessage(payload: KeyedMessage | null | undefined, lang: Lang): string {
  return translateServer(payload?.message, payload?.message_key, payload?.message_params, lang);
}

export function tExplanation(payload: KeyedExplanation | null | undefined, lang: Lang): string {
  return translateServer(payload?.explanation, payload?.explanation_key, payload?.explanation_params, lang);
}

export function tTableDescription(payload: TableDescriptionPayload | null | undefined, lang: Lang): string {
  return translateServer(payload?.description, payload?.description_key, payload?.description_params, lang);
}

interface LanguageContextValue {
  lang: Lang;
  toggleLang: () => void;
  t: (key: string, params?: Record<string, string | number>) => string;
}

const DICTIONARY: Record<string, { ar: string; en: string }> = {
  home: { ar: "الرئيسية", en: "Home" },
  back: { ar: "رجوع", en: "Back" },
  logout: { ar: "تسجيل الخروج", en: "Logout" },
  chooseSystem: { ar: "اختيار النظام", en: "Choose System" },
  excelImport: { ar: "إضافة ملفات إكسل", en: "Add Excel Files" },
  askData: { ar: "اسأل عن بياناتك", en: "Ask About Your Data" },
  permissions: { ar: "الصلاحيات", en: "Permissions" },
  appTitle: { ar: "UNIVERSAL DATA INPUT AI AGENT", en: "UNIVERSAL DATA INPUT AI AGENT" },
  "nav.aiPowered": { ar: "مدعوم بالذكاء الاصطناعي", en: "AI Powered" },
  "nav.mainNav": { ar: "التنقل الرئيسي", en: "Main navigation" },
  "nav.lightMode": { ar: "الوضع الفاتح", en: "Light mode" },
  "nav.darkMode": { ar: "الوضع الداكن", en: "Dark mode" },
  copyright: {
    ar: "جميع الحقوق محفوظة © Huda Elmuthefer",
    en: "All rights reserved © Huda Elmuthefer",
  },

  // ---- about page ----
  "about.linkLabel": { ar: "من نحن", en: "About" },
  "about.title": { ar: "من نحن", en: "About" },
  "about.name": { ar: "Huda Elmuthefer", en: "Huda Elmuthefer" },
  "about.role": {
    ar: "مطوّرة ومالكة منصة UNIVERSAL DATA INPUT AI AGENT",
    en: "Developer & owner of UNIVERSAL DATA INPUT AI AGENT",
  },
  "about.backToLogin": { ar: "← العودة لتسجيل الدخول", en: "← Back to login" },

  // ---- home ----
  "home.welcomeSection": { ar: "رسالة الترحيب", en: "Welcome message" },
  "home.kicker": { ar: "منصة استيراد الجداول", en: "Table import platform" },
  "home.welcome": {
    ar: "أهلاً بك، {name} 👋 — احضر كوب قهوتك☕، ودَع الوكيل الذكي يتولى عناء البيانات!",
    en: "Welcome, {name} 👋 — Grab your coffee ☕, and let the Smart Agent handle the heavy data!",
  },
  "home.guest": { ar: "ضيف", en: "Guest" },
  "home.welcomeDesc": {
    ar: "منظومة UniversalImportAgent تدعم عملك بالذكاء الاصطناعي: مطابقة تلقائية للبيانات، معالجة فورية للملفات، ودقة تتجاوز التوقعات في كل عملية استيراد.",
    en: "The UniversalImportAgent platform powers your work with AI: automatic data matching, instant file processing, and accuracy that exceeds expectations on every import.",
  },
  "home.quickActions": { ar: "ابدأ من هنا", en: "Quick actions" },
  "home.cardSystemsDesc": {
    ar: "سجّل أنظمتك الهدف واكتشف جداولها تلقائياً.",
    en: "Register target systems and discover their tables automatically.",
  },
  "home.cardSystemsAction": { ar: "اختر النظام", en: "Choose system" },
  "home.cardImportDesc": {
    ar: "ارفع Excel أو CSV، طابق الأعمدة، واستورد بثقة.",
    en: "Upload Excel or CSV, map columns, and import with confidence.",
  },
  "home.cardImportAction": { ar: "بدء استيراد", en: "Start import" },
  "home.cardAskDesc": {
    ar: "اسأل عن بياناتك  واحصل على إجابات فورية.",
    en: "Ask about your data in natural language and get instant answers.",
  },
  "home.cardAskAction": { ar: "اسأل الآن", en: "Ask now" },
  "home.cardPermissionsDesc": {
    ar: "أدر المستخدمين والصلاحيات وإعدادات الذكاء الاصطناعي.",
    en: "Manage users, permissions, and AI settings.",
  },
  "home.cardPermissionsAction": { ar: "إدارة الصلاحيات", en: "Manage access" },

  // ---- living agent (home) ----
  "agent.neuralActivity": { ar: "النشاط العصبي", en: "Neural Activity" },
  "agent.inputStatus": { ar: "حالة الإدخال", en: "Input Status" },
  "agent.readiness": { ar: "الجاهزية", en: "Readiness" },
  "agent.state.idle.input": { ar: "بانتظار الإدخال", en: "Waiting for input" },
  "agent.state.attention.input": { ar: "ملف يحوم فوق الصفحة...", en: "A file is hovering over the page..." },
  "agent.state.receiving.input": { ar: "تم استلام الملف", en: "File received" },
  "agent.state.analyzing.input": { ar: "جارٍ بدء التحليل...", en: "Starting analysis..." },
  "agent.readiness.idle": { ar: "جاهز", en: "Ready" },
  "agent.readiness.attention": { ar: "بانتظار الإفلات", en: "Awaiting drop" },
  "agent.readiness.receiving": { ar: "تم الاستلام ✓", en: "Received ✓" },
  "agent.readiness.analyzing": { ar: "جارٍ التجهيز", en: "Preparing" },
  "agent.bubble.idle": {
    ar: "أهلاً بك يا {name}! أسقط ملف الإكسل هنا في أي مكان من الصفحة، أو اختر طريقة الإدخال أدناه للبدء.",
    en: "Welcome, {name}! Drop your Excel file anywhere on this page, or choose an input method below to get started.",
  },
  "agent.bubble.attention": {
    ar: "أفلت الملف الآن لبدء التحليل...",
    en: "Release the file now to start the analysis...",
  },
  "agent.bubble.receiving": {
    ar: "تم استلام الملف! جارٍ تجهيزه...",
    en: "File received! Getting it ready...",
  },
  "agent.bubble.analyzing": {
    ar: "ممتاز! جارٍ نقلك إلى صفحة الاستيراد...",
    en: "Great! Taking you to the import page...",
  },
  "agent.bubble.invalidFile": {
    ar: "هذه الصيغة غير مدعومة ({name}). الصيغ المقبولة فقط: xlsx، xls، csv.",
    en: "This file type isn't supported ({name}). Only xlsx, xls, and csv are accepted.",
  },
  "agent.uploadButton.title": { ar: "رفع ملف Excel", en: "Upload Excel File" },
  "agent.uploadButton.subtitle": { ar: "xlsx، xls، csv", en: "xlsx, xls, csv" },
  "agent.systemsButton.title": { ar: "اختيار النظام الهدف", en: "Choose Target System" },
  "agent.systemsButton.subtitle": { ar: "سجّل أو حدّد نظاماً", en: "Register or select a system" },
  "agent.askButton.title": { ar: "اسأل عن البيانات", en: "Ask About Data" },
  "agent.askButton.subtitle": { ar: "بلغة طبيعية", en: "In plain language" },

  // ---- sound toggle ----
  "nav.muteSounds": { ar: "كتم أصوات الوكيل", en: "Mute agent sounds" },
  "nav.unmuteSounds": { ar: "تشغيل أصوات الوكيل", en: "Unmute agent sounds" },

  // ---- common ----
  "common.loading": { ar: "جارٍ التحميل...", en: "Loading..." },
  "common.save": { ar: "حفظ", en: "Save" },
  "common.cancel": { ar: "إلغاء", en: "Cancel" },
  "common.edit": { ar: "تعديل", en: "Edit" },
  "common.yes": { ar: "نعم", en: "Yes" },
  "common.no": { ar: "لا", en: "No" },
  "common.active": { ar: "نشط", en: "Active" },
  "common.inactive": { ar: "معطَّل", en: "Inactive" },
  "common.success": { ar: "نجح", en: "Success" },
  "common.failed": { ar: "فشل", en: "Failed" },
  "common.noContent": { ar: "لا يوجد محتوى.", en: "No content." },
  "common.name": { ar: "الاسم", en: "Name" },
  "common.email": { ar: "البريد", en: "Email" },
  "common.role": { ar: "الدور", en: "Role" },
  "common.status": { ar: "الحالة", en: "Status" },
  "common.password": { ar: "كلمة المرور", en: "Password" },
  "common.fullName": { ar: "الاسم الكامل", en: "Full Name" },
  "common.emailAddress": { ar: "البريد الإلكتروني", en: "Email Address" },
  "common.field": { ar: "الحقل", en: "Field" },
  "common.type": { ar: "النوع", en: "Type" },
  "common.primaryKey": { ar: "مفتاح أساسي", en: "Primary Key" },
  "common.host": { ar: "المضيف", en: "Host" },
  "common.port": { ar: "المنفذ", en: "Port" },
  "common.username": { ar: "اسم المستخدم", en: "Username" },
  "common.databaseName": { ar: "اسم قاعدة البيانات", en: "Database Name" },
  "common.selectPlaceholder": { ar: "— اختر —", en: "— Select —" },

  // ---- choose system ----
  "cs.title": { ar: "اختيار النظام", en: "Choose System" },
  "cs.addProgram": { ar: "+ إضافة برنامج جديد", en: "+ Add New Program" },
  "cs.noSystems": { ar: "لا توجد أنظمة مسجَّلة بعد.", en: "No systems registered yet." },
  "cs.analyzeFailed": { ar: "فشل التحليل", en: "Analysis failed" },
  "cs.saveFailed": { ar: "فشل الحفظ", en: "Save failed" },
  "cs.testFailed": { ar: "فشل اختبار الاتصال", en: "Connection test failed" },
  "cs.discoverFailed": { ar: "فشل اكتشاف البنية", en: "Schema discovery failed" },
  "cs.tableDetailFailed": { ar: "فشل جلب تفاصيل الجدول", en: "Failed to fetch table details" },
  "cs.addProgramTitle": { ar: "إضافة برنامج جديد", en: "Add New Program" },
  "cs.wizardSubtitle": {
    ar: "دع الوكيل الذكي يكتشف طريقة الاتصال بالنظام تلقائياً",
    en: "Let the smart agent detect the connection method automatically",
  },
  "cs.localCardTitle": {
    ar: "برنامج على هذه الحاسبة أو الشبكة المحلية",
    en: "Program on this computer or local network",
  },
  "cs.localCardSubtitle": {
    ar: "اختر مجلد البرنامج أو الملف التنفيذي (.exe) — سيتعرّف الوكيل على قاعدة البيانات تلقائياً.",
    en: "Choose the program folder or executable (.exe) — the agent will detect the database automatically.",
  },
  "cs.browse": { ar: "استعراض", en: "Browse" },
  "cs.remoteCardTitle": { ar: "برنامج على سيرفر أو الإنترنت", en: "Program on a server or the Internet" },
  "cs.analyzeConnection": { ar: "تحليل الاتصال", en: "Analyze Connection" },
  "cs.discoveryResult": { ar: "نتيجة الاكتشاف", en: "Discovery Result" },
  "cs.detectedType": { ar: "النوع المكتشف: ", en: "Detected Type: " },
  "cs.confidence": { ar: "ثقة: ", en: "Confidence: " },
  "cs.filesFoundInFolder": { ar: "الملفات الموجودة في المجلد", en: "Files found in folder" },
  "cs.continue": { ar: "استمرار", en: "Continue" },
  "cs.manualSetup": { ar: "إعداد يدوي", en: "Manual Setup" },
  "cs.systemName": { ar: "اسم النظام", en: "System Name" },
  "cs.systemCode": { ar: "رمز النظام (فريد)", en: "System Code (unique)" },
  "cs.systemCodeHint": {
    ar: "معرّف قصير بالإنجليزية لتمييز هذا النظام داخل التطبيق فقط (مثل: melak أو hr_system). يُولَّد تلقائياً من اسم المجلد عند الاستعراض — غيّره إن رغبت.",
    en: "A short English identifier for this system inside the app only (e.g. melak or hr_system). Auto-filled from the folder name when you browse — change it if you like.",
  },
  "cs.environment": { ar: "البيئة", en: "Environment" },
  "cs.envDevelopment": { ar: "تطوير", en: "Development" },
  "cs.envTesting": { ar: "اختبار", en: "Testing" },
  "cs.envProduction": { ar: "إنتاج", en: "Production" },
  "cs.connectionMode": { ar: "وضع الاتصال", en: "Connection Mode" },
  "cs.directDatabase": { ar: "قاعدة بيانات مباشرة", en: "Direct Database" },
  "cs.baseUrl": { ar: "الرابط الأساسي", en: "Base URL" },
  "cs.databaseType": { ar: "نوع قاعدة البيانات", en: "Database Type" },
  "cs.dbFilePath": { ar: "مسار ملف .db", en: ".db File Path" },
  "cs.programFolder": { ar: "مجلد البرنامج", en: "Program Folder" },
  "cs.programFolderHint": {
    ar: "اختر مجلد البرنامج (أو الملف التنفيذي .exe) — سيتم اكتشاف قاعدة البيانات تلقائياً",
    en: "Choose the program folder (or .exe file) — the database will be detected automatically",
  },
  "cs.detectedDbPath": { ar: "قاعدة البيانات المكتشفة", en: "Detected Database" },
  "cs.browseProgramFolder": { ar: "استعراض مجلد البرنامج", en: "Browse Program Folder" },
  "cs.noDbDetectedYet": { ar: "لم تُكتشَف قاعدة بيانات بعد — اختر مجلد البرنامج", en: "No database detected yet — browse for the program folder" },
  "cs.backToList": { ar: "رجوع للقائمة", en: "Back to List" },
  "cs.testConnection": { ar: "اختبار الاتصال", en: "Test Connection" },
  "cs.discoverSchema": { ar: "اكتشاف البنية", en: "Discover Schema" },
  "cs.discoverTables": { ar: "اكتشاف الجداول", en: "Discover Tables" },
  "cs.tableFieldCount": { ar: "{count} حقلاً", en: "{count} field(s)" },
  "cs.dbTypeUnknown": { ar: "غير معروف", en: "Unknown" },

  // ---- excel import ----
  "ei.welcomeChat": {
    ar: "مرحباً! اختر النظام الهدف وارفع ملف إكسل أو CSV. يمكنك تحديد الجدول تلقائياً بالمطابقة أو اختياره يدوياً.",
    en: "Welcome! Choose the target system and upload an Excel or CSV file. You can auto-detect the table by matching or pick it manually.",
  },
  "ei.uploadedFile": { ar: "رفعت الملف", en: "Uploaded file" },
  "ei.uploadFailed": { ar: "فشل رفع الملف", en: "File upload failed" },
  "ei.uploadLabel": { ar: "رفع ملف Excel أو CSV", en: "Upload an Excel or CSV file" },
  "ei.uploadHint": {
    ar: "الصيغ المدعومة: .xlsx، .xls، .csv",
    en: "Supported formats: .xlsx, .xls, .csv",
  },
  "ei.errorPrefix": { ar: "حدث خطأ", en: "An error occurred" },
  "ei.mappingProposedAI": { ar: "بمساعدة الذكاء الاصطناعي", en: "with AI assistance" },
  "ei.mappingProposedDeterministic": { ar: "بمطابقة نصية حتمية", en: "with deterministic text matching" },
  "ei.mappingProposedPrefix": { ar: "اقترحت مطابقة الأعمدة", en: "Column mapping suggested" },
  "ei.mappingProposedSuffix": {
    ar: "راجع الجدول أدناه وعدّل ما تحتاج قبل المعاينة.",
    en: "Review the table below and adjust as needed before previewing.",
  },
  "ei.proposeMappingFailed": { ar: "فشل اقتراح المطابقة", en: "Failed to suggest mapping" },
  "ei.previewFailed": { ar: "فشل التحضير للمعاينة", en: "Failed to prepare preview" },
  "ei.executeWarningProduction": {
    ar: "تحذير: هذا نظام Production حقيقي. هل تريد تنفيذ الاستيراد فعلياً؟",
    en: "Warning: this is a real Production system. Do you really want to execute the import?",
  },
  "ei.executeWarning": {
    ar: "هل تريد تنفيذ الاستيراد فعلياً في قاعدة البيانات الهدف؟",
    en: "Do you want to actually execute the import into the target database?",
  },
  "ei.executeFailed": { ar: "فشل تنفيذ الاستيراد", en: "Import execution failed" },
  "ei.importCompleted": { ar: "اكتمل الاستيراد", en: "Import completed" },
  "ei.executeDuplicateWarning": {
    ar: "تنبيه: {count} سجل مطابق تماماً لبيانات موجودة (أو مكرَّر داخل الملف) ولن يُستورد.",
    en: "{count} record(s) exactly match existing data (or repeat in the file) and will not be imported.",
  },
  "ei.executeConflictWarning": {
    ar: "تنبيه: {count} سجل فيه تعارض (قيمة مختلفة عن الموجود) ولن يُستورد.",
    en: "{count} record(s) have conflicting values compared to existing data and will not be imported.",
  },
  "ei.executeMergeNotice": {
    ar: "سيتم إكمال {count} سجل موجود بحقول جديدة فقط (الحقول الفارغة) دون نسخ البيانات المكررة.",
    en: "{count} existing record(s) will be complemented with new fields only (empty columns), without duplicating data.",
  },
  "ei.previewDuplicateNotice": {
    ar: "يوجد {count} سجل مطابق تماماً — لن يُستورد. راجع الصفوف المعلَّمة «مكرَّر».",
    en: "{count} exact duplicate record(s) will not be imported. Review rows marked duplicate.",
  },
  "ei.previewMergeNotice": {
    ar: "يوجد {count} سجل سيُكمَّل بحقول جديدة فقط (إكمال بيانات).",
    en: "{count} record(s) will complement existing data with new fields only.",
  },
  "ei.previewConflictNotice": {
    ar: "يوجد {count} سجل فيه تعارض مع بيانات موجودة — لن يُستورد.",
    en: "{count} record(s) conflict with existing data and will not be imported.",
  },
  "ei.executeProceedQuestion": {
    ar: "هل تريد متابعة الاستيراد؟",
    en: "Do you want to continue with the import?",
  },
  "ei.noRowsToImport": {
    ar: "لا توجد سجلات جديدة محدَّدة للاستيراد.",
    en: "No new records are selected for import.",
  },
  "ei.importSuccessDetail": {
    ar: "تمت العملية بنجاح.",
    en: "The operation completed successfully.",
  },
  "ei.newRowsSuffix": { ar: "صف جديد", en: "new row(s)" },
  "ei.duplicatesSkippedSuffix": { ar: "مكرَّر مُتجاوَز", en: "duplicate(s) skipped" },
  "ei.failedSuffix": { ar: "فاشل", en: "failed" },
  "ei.pageTitle": { ar: "إضافة ملفات إكسل", en: "Add Excel Files" },
  "ei.pageSubtitle": {
    ar: "رفع الملف، مطابقة الأعمدة، المعاينة، ثم الاستيراد الفعلي بعد موافقتك",
    en: "Upload the file, map columns, preview, then execute the actual import after your approval",
  },
  "ei.targetSystem": { ar: "النظام الهدف", en: "Target System" },
  "ei.targetTable": { ar: "الجدول الهدف", en: "Target Table" },
  "ei.tableSelectionMode": { ar: "طريقة تحديد الجدول", en: "Table selection" },
  "ei.tableModeAuto": { ar: "تحديد تلقائي", en: "Auto-detect" },
  "ei.tableModeManual": { ar: "اختيار يدوي", en: "Choose manually" },
  "ei.tableModeAutoHint": {
    ar: "يُطابق أعمدة الملف مع جداول النظام ويختار الأنسب تلقائياً.",
    en: "Matches file columns to system tables and picks the best fit automatically.",
  },
  "ei.tableModeManualHint": {
    ar: "اختر الجدول من القائمة بنفسك قبل اقتراح مطابقة الأعمدة.",
    en: "Pick the table from the list yourself before suggesting column mapping.",
  },
  "ei.detectedTable": { ar: "الجدول المحدّد", en: "Selected table" },
  "ei.detectTable": { ar: "تحديد الجدول بالمطابقة", en: "Detect table by matching" },
  "ei.redetectTable": { ar: "إعادة تحديد الجدول", en: "Re-detect table" },
  "ei.analyzing": { ar: "جارٍ التحليل...", en: "Analyzing..." },
  "ei.suggestMapping": { ar: "اقترح مطابقة الأعمدة", en: "Suggest Column Mapping" },
  "ei.nextStep": { ar: "الخطوة التالية", en: "Next step" },
  "ei.selectedTableLabel": { ar: "الجدول المختار", en: "Selected table" },
  "ei.pickTableFirst": { ar: "اختر الجدول الهدف من القائمة أدناه أو من «اختيار يدوي».", en: "Choose the target table from the list below or via manual selection." },
  "ei.suggestMappingDisabled": { ar: "حدّد الجدول أولاً لتفعيل مطابقة الأعمدة.", en: "Select a table first to enable column mapping." },
  "ei.columnMapping": { ar: "مطابقة الأعمدة", en: "Column Mapping" },
  "ei.excelColumn": { ar: "عمود الإكسل", en: "Excel Column" },
  "ei.targetField": { ar: "الحقل الهدف", en: "Target Field" },
  "ei.confidenceLabel": { ar: "الثقة", en: "Confidence" },
  "ei.tableDescription": { ar: "الوصف", en: "Description" },
  "ei.noMapping": { ar: "— بلا مطابقة —", en: "— No Mapping —" },
  "ei.preview": { ar: "معاينة", en: "Preview" },
  "ei.previewTitle": { ar: "المعاينة", en: "Preview" },
  "ei.previewReady": { ar: "جاهزة المعاينة: {count} صفاً — راجع الجدول أدناه.", en: "Preview ready: {count} row(s) — review the table below." },
  "ei.previewRowCount": { ar: "{count} صفاً", en: "{count} row(s)" },
  "ei.previewColumnCount": { ar: "{count} عموداً", en: "{count} column(s)" },
  "ei.previewRequiredField": { ar: "حقل إلزامي", en: "Required field" },
  "ei.newLabel": { ar: "جديد", en: "New" },
  "ei.duplicateLabel": { ar: "مكرَّر", en: "Duplicate" },
  "ei.mergeLabel": { ar: "إكمال", en: "Complement" },
  "ei.conflictLabel": { ar: "تعارض", en: "Conflict" },
  "ei.errorLabel": { ar: "خطأ", en: "Error" },
  "ei.mappedFields": { ar: "الحقول المُحوَّلة", en: "Mapped Fields" },
  "ei.confirmImport": { ar: "تأكيد واستيراد", en: "Confirm & Import" },
  "ei.importResultTitle": { ar: "نتيجة الاستيراد", en: "Import Result" },
  "ei.createdPrefix": { ar: "تم إنشاء", en: "Created" },
  "ei.newRecordsSuffix": { ar: "سجل جديد.", en: "new record(s)." },
  "ei.skippedPrefix": { ar: "تم تجاوز", en: "Skipped" },
  "ei.duplicateRecordsSuffix": { ar: "سجل مكرَّر.", en: "duplicate record(s)." },
  "ei.rowLabel": { ar: "صف", en: "Row" },
  "ei.detectingTable": { ar: "جارٍ تحديد الجدول المناسب...", en: "Detecting the matching table..." },
  "ei.tableAutoSelected": {
    ar: "أفضل تطابق: الجدول \"{table}\" ({matched} من {total} أعمدة متطابقة). تم اختياره تلقائياً — يمكنك التبديل إلى «اختيار يدوي» لتغييره.",
    en: 'Best match: table "{table}" ({matched} of {total} columns matched). Selected automatically — switch to "Choose manually" to change it.',
  },
  "ei.tableAmbiguous": {
    ar: "لم أستطع تحديد الجدول بثقة كافية. أقرب التطابقات أدناه — اختر الجدول الصحيح أو بدّل إلى «اختيار يدوي»:",
    en: "I couldn't confidently pick a single table. Closest matches below — choose the right one or switch to manual selection:",
  },
  "ei.tableNoMatch": {
    ar: "لم أجد جدولاً يتطابق مع أعمدة هذا الملف. بدّل إلى «اختيار يدوي» واختر الجدول من القائمة.",
    en: "I couldn't find a table matching this file's columns. Switch to manual selection and pick the table from the list.",
  },
  "ei.tableAiFailed": {
    ar: "المطابقة التلقائية تعتمد على الذكاء الاصطناعي، وهو غير متاح حالياً (انقطاع أو بطء). جرّب لاحقاً أو بدّل إلى «اختيار يدوي».",
    en: "Automatic matching relies on AI, which is temporarily unavailable (outage or slowness). Try again later or switch to manual selection.",
  },
  "ei.tableAiUnavailable": {
    ar: "المطابقة التلقائية تعتمد على الذكاء الاصطناعي، وهو غير مُفعَّل. أضِف مفتاح GEMINI_API_KEY أو بدّل إلى «اختيار يدوي».",
    en: "Automatic matching relies on AI, which is not enabled. Add a GEMINI_API_KEY or switch to manual selection.",
  },
  "ei.mappingAiFailed": {
    ar: "مطابقة الأعمدة بالذكاء الاصطناعي غير متاحة حالياً — تم استخدام مطابقة نصية بديلة. راجع كل عمود يدوياً قبل المعاينة.",
    en: "AI column mapping is temporarily unavailable — a text-based fallback was used. Review each column manually before previewing.",
  },
  "ei.mappingAiFailedQuota": {
    ar: "تم تجاوز حصة Gemini المجانية (حد ~20 طلب/دقيقة). انتظر دقيقة ثم أعد «اقترح مطابقة الأعمدة»، أو أكمل المطابقة يدوياً من القائمة.",
    en: "Gemini free-tier quota exceeded (~20 requests/min). Wait a minute and retry, or map columns manually from the dropdown.",
  },
  "ei.mappingAiFailedTimeout": {
    ar: "انتهت مهلة طلب الذكاء الاصطناعي (الجدول كبير أو الشبكة بطيئة). أعد المحاولة أو أكمل المطابقة يدوياً.",
    en: "The AI request timed out (large table or slow network). Retry or map columns manually.",
  },
  "ei.suggestTableFailed": { ar: "فشل تحديد الجدول تلقائياً", en: "Automatic table detection failed" },
  "ei.matchedOf": { ar: "{matched} من {total} أعمدة", en: "{matched} of {total} columns" },
  "ei.useThisTable": { ar: "استخدام هذا الجدول", en: "Use this table" },
  "ei.selectAll": { ar: "تحديد الكل", en: "Select All" },
  "ei.deselectAll": { ar: "إلغاء تحديد الكل", en: "Deselect All" },
  "ei.selectedOf": { ar: "استيراد {selected} من {total} سجل جديد", en: "Import {selected} of {total} new record(s)" },
  "ei.existingRecordLabel": { ar: "السجل الموجود", en: "Existing record" },
  "ei.skippedUnselectedSuffix": { ar: "سجل غير مؤشَّر (تم تجاوزه)", en: "unselected record(s) (skipped)" },
  "ei.qualityWarningLabel": { ar: "تحقق", en: "Review" },
  "ei.qualityWarningTitle": { ar: "تحذيرات جودة البيانات", en: "Data quality warnings" },
  "ei.qualityIssue.trim_whitespace": { ar: "مسافات زائدة في البداية/النهاية", en: "Leading/trailing whitespace" },
  "ei.qualityIssue.double_spaces": { ar: "مسافات مزدوجة داخل النص", en: "Double spaces inside text" },
  "ei.qualityIssue.letter_elongation": { ar: "تطويل غير طبيعي للحروف", en: "Abnormal letter elongation" },
  "ei.qualityIssue.arabic_digits": { ar: "أرقام عربية/فارسية مختلطة", en: "Mixed Arabic/Persian digits" },
  "ei.qualityIssue.invisible_chars": { ar: "رموز غير مرئية", en: "Invisible characters" },
  "ei.qualityIssue.unexpected_chars": { ar: "رموز غير متوقعة", en: "Unexpected characters" },
  "ei.qualityIssue.wrong_decimal_separator": { ar: "فاصل عشري خاطئ", en: "Wrong decimal separator" },
  "ei.qualitySuggested": { ar: "بعد التنظيف", en: "After cleaning" },
  "ei.applyCleanup": { ar: "موافقة على التنظيف", en: "Apply cleaning" },
  "ei.ignoreCleanup": { ar: "تجاهل", en: "Ignore" },
  "ei.cleanupApplied": { ar: "تمت الموافقة على التنظيف", en: "Cleaning approved" },
  "ei.cleanupIgnored": { ar: "تم التجاهل", en: "Ignored" },

  // ---- import duplicate / merge matching ----
  "ei.matchKeysTitle": { ar: "مفاتيح المطابقة", en: "Match Keys" },
  "ei.matchKeysHint": {
    ar: "اختياري: حدّد عمود هوية فريد (رقم وظيفي، رقم هوية) ليُستخدم أولاً في مطابقة السجلات، وهو أدق من الاسم. بلا تحديد، تُطابق السجلات تلقائياً بالاسم الكامل بعد تطبيعه.",
    en: "Optional: pick a unique identifier column (employee number, national ID) to match records first — more precise than the name. With none chosen, records are matched automatically by the normalized full name.",
  },
  "ei.matchKeyFieldsLabel": { ar: "أعمدة المفتاح (هوية فريدة)", en: "Key columns (unique identifier)" },
  "ei.nameMatchFieldsLabel": {
    ar: "حقول الاسم الكامل (اختر أكثر من حقل إن كان الاسم مقسَّماً)",
    en: "Full-name field(s) (pick more than one if the name is split into parts)",
  },
  "ei.summaryNew": { ar: "جديد", en: "New" },
  "ei.summaryMerge": { ar: "إكمال", en: "Complete" },
  "ei.summaryNeedsDecision": { ar: "يحتاج قرارًا", en: "Needs decision" },
  "ei.summaryNoChange": { ar: "بلا تغيير", en: "No change" },
  "ei.needsDecisionLabel": { ar: "يحتاج قرار", en: "Needs decision" },
  "ei.willCompleteFields": { ar: "سيُكمَّل: {fields}", en: "Will complete: {fields}" },
  "ei.matchedCandidatesCount": {
    ar: "تطابق {count} سجل — اختر إجراءً",
    en: "{count} matching record(s) found — choose an action",
  },
  "ei.decisionSkip": { ar: "تخطّي", en: "Skip" },
  "ei.decisionCreateNew": { ar: "إنشاء سجل جديد", en: "Create new record" },
  "ei.decisionMergePrefix": { ar: "الإكمال على:", en: "Complete onto:" },

  // ---- column split ----
  "split.title": { ar: "تقسيم العمود", en: "Split Column" },
  "split.splitButton": { ar: "تقسيم إلى عدة حقول", en: "Split into multiple fields" },
  "split.edit": { ar: "تعديل التقسيم", en: "Edit split" },
  "split.remove": { ar: "إلغاء التقسيم", en: "Remove split" },
  "split.modeLabel": { ar: "طريقة التقسيم", en: "Split method" },
  "split.modeDelimiter": { ar: "بفاصل", en: "By delimiter" },
  "split.modePositions": { ar: "بموضع ثابت", en: "By fixed position" },
  "split.delimiterLabel": { ar: "الفاصل", en: "Delimiter" },
  "split.delimiterPlaceholder": { ar: "مثال: مسافة أو فاصلة", en: "e.g. space or comma" },
  "split.positionsHint": {
    ar: "أضف مواضع القطع (عدد الأحرف من بداية النص)",
    en: "Add cut positions (character count from the start of the text)",
  },
  "split.addPosition": { ar: "+ إضافة موضع", en: "+ Add position" },
  "split.removePosition": { ar: "حذف", en: "Remove" },
  "split.fieldsHint": { ar: "الحقول الهدف بالترتيب (حقلان على الأقل)", en: "Target fields in order (at least 2)" },
  "split.addField": { ar: "+ إضافة حقل", en: "+ Add field" },
  "split.removeField": { ar: "حذف", en: "Remove" },
  "split.previewTitle": { ar: "معاينة حية", en: "Live Preview" },
  "split.sourceValue": { ar: "القيمة الأصلية", en: "Source Value" },
  "split.apply": { ar: "تطبيق", en: "Apply" },
  "split.arabicNameAware": {
    ar: "قواعد الأسماء العربية: دمج «عبد» مع الكلمة التالية (مثل: عبد الباقي، عبد العظيم)",
    en: 'Arabic name rules: keep "Abd/عبد" with the next word (e.g. Abd Al-Baqi, عبد العظيم)',
  },

  // ---- mapping edit chat ----
  "mchat.title": { ar: "تعديل المطابقة عبر الدردشة", en: "Edit Mapping via Chat" },
  "mchat.hint": {
    ar: 'مثال: "قسم حقل الاسم الثلاثي" ثم "قسمه الى name1,name2,name3,name4" · "الصافي -> Total" · "اكتشف المطابقات"',
    en: 'e.g. "split the full-name column" then "split it into name1,name2,name3,name4" · "Net -> Total" · "discover mappings"',
  },
  "mchat.placeholder": { ar: "اكتب طلب التعديل هنا...", en: "Type your edit request here..." },
  "mchat.send": { ar: "إرسال", en: "Send" },
  "mchat.thinking": { ar: "جارٍ التحليل...", en: "Analyzing..." },
  "mchat.aiUnavailable": {
    ar: "تعديل المطابقة عبر الدردشة يحتاج مفتاح Gemini API مُفعَّلاً في إعدادات الخادم.",
    en: "Editing the mapping via chat needs an active Gemini API key configured on the server.",
  },
  "mchat.notUnderstood": {
    ar: 'لم أفهم الطلب. جرّب صيغة مثل: "اضف 1 code الى ISHiring" أو "الصافي -> Total" — استخدم أسماء الأعمدة والحقول كما تظهر في الجدول.',
    en: 'Could not parse that request. Try: "map 1 code to ISHiring" or "Net -> Total" — use column/field names exactly as shown in the table.',
  },
  "mchat.reassigned": { ar: "تم: العمود \"{column}\" ← {field}", en: 'Done: column "{column}" → {field}' },
  "mchat.batchMapped": { ar: "تم اكتشاف ومطابقة {count} عمود/أعمدة تلقائياً.", en: "Discovered and mapped {count} column(s) automatically." },
  "mchat.ambiguousField": {
    ar: "وجدت أكثر من حقل يطابق طلبك لعمود \"{column}\". أي واحد تقصد؟",
    en: 'More than one field matches your request for column "{column}". Which one do you mean?',
  },
  "mchat.ambiguousColumn": {
    ar: "وجدت أكثر من عمود يطابق طلبك للحقل \"{field}\". أي واحد تقصد؟",
    en: 'More than one column matches your request for field "{field}". Which one do you mean?',
  },
  "mchat.pendingSplit": {
    ar: "تم تحديد عمود \"{column}\" للتقسيم. اكتب الحقول الآن، مثل: name1,name2,name3,name4",
    en: 'Column "{column}" is ready to split. Now type the fields, e.g. name1,name2,name3,name4',
  },
  "mchat.split": { ar: "تم تقسيم العمود \"{column}\" إلى: {fields}", en: 'Split column "{column}" into: {fields}' },
  "mchat.failed": { ar: "فشل تنفيذ طلب التعديل", en: "Failed to process the edit request" },
  "mchat.smartSuggestion": { ar: "مقترح ذكياً", en: "Smart suggestion" },
  "mchat.proactiveSplit": {
    ar: "💡 لاحظت أن عمود \"{column}\" يحتوي أسماء كاملة. أقترح تقسيمه إلى: {fields} (ثقة {confidence}%). {reason}",
    en: '💡 Column "{column}" appears to hold full names. Suggest splitting into: {fields} ({confidence}% confidence). {reason}',
  },
  "mchat.applySplit": { ar: "تطبيق التقسيم", en: "Apply split" },

  // ---- ask data (page 5) ----
  "ask.pageTitle": { ar: "اسأل عن بياناتك", en: "Ask About Your Data" },
  "ask.runtimeStatus": { ar: "حالة محركات الإجابة", en: "Answer engines status" },
  "ask.dbBotReady": { ar: "بوت قاعدة البيانات جاهز", en: "Database bot ready" },
  "ask.dbBotNeedsSystem": { ar: "اختر نظاماً لتفعيل بوت قاعدة البيانات", en: "Choose a system to enable the database bot" },
  "ask.geminiReady": { ar: "Gemini متصل", en: "Gemini connected" },
  "ask.geminiUnavailableShort": { ar: "Gemini غير متصل — بوت قاعدة البيانات سيبقى يعمل", en: "Gemini offline — database bot still works" },
  "ask.pageSubtitle": {
    ar: "اختر النظام ثم اسأل بلغة طبيعية عن بياناته — قراءة فقط، لا تعديل",
    en: "Choose a system, then ask about its data in plain language — read-only, never modifies anything",
  },
  "ask.welcomeChat": {
    ar: "مرحباً! اختر النظام الهدف أولاً، ثم اسأل عن بياناته، مثل: \"هل أحمد محمد موجود؟\" أو \"ما راتب أحمد محمد؟\"",
    en: 'Welcome! First choose the target system, then ask about its data, e.g.: "Is Ahmed Mohammed in the system?" or "What is Ahmed Mohammed\'s salary?"',
  },
  "ask.inputPlaceholder": { ar: "اكتب سؤالك هنا...", en: "Type your question here..." },
  "ask.send": { ar: "إرسال", en: "Send" },
  "ask.thinking": { ar: "جارٍ البحث...", en: "Searching..." },
  "ask.chooseSystemFirst": { ar: "اختر النظام الهدف أولاً", en: "Choose the target system first" },
  "ask.askFailed": { ar: "فشل الاستعلام", en: "Query failed" },
  "ask.aiUnavailable": {
    ar: "الفهم الدلالي للأسئلة يحتاج مفتاح Gemini API مُفعَّلاً في إعدادات الخادم. الرجاء إضافته أولاً.",
    en: "Understanding questions needs an active Gemini API key configured on the server. Please add one first.",
  },
  "ask.noMatchingTable": {
    ar: "لم أتمكن من تحديد أي جدول في هذا النظام يخص سؤالك.",
    en: "I couldn't find any table in this system relevant to your question.",
  },
  "ask.availableTablesAnswer": {
    ar: "الجداول المتاحة في النظام هي: {tables}",
    en: "Available tables in this system: {tables}",
  },
  "ask.countAnswer": {
    ar: "عدد السجلات في جدول {table} هو {count}.",
    en: "Table {table} contains {count} records.",
  },
  "ask.personExists": {
    ar: "نعم، وجدت بيانات مطابقة للاسم {name} في قاعدة البيانات المختارة.",
    en: "Yes. I found data matching {name} in the selected database.",
  },
  "ask.personNotFound": {
    ar: "لم أجد بيانات مطابقة للاسم {name} في قاعدة البيانات المختارة.",
    en: "I could not find data matching {name} in the selected database.",
  },
  "ask.noTableReason.gemini_empty_response": {
    ar: "Gemini لم يُرجع استجابة صالحة. بوت قاعدة البيانات المحلي سيستمر بالعمل للأسئلة التي يستطيع تحليلها مباشرة.",
    en: "No response from AI — check the Gemini API key in settings.",
  },
  "ask.noTableReason.no_table_identified": {
    ar: "لم أستطع ربط سؤالك بأي جدول — جرّب ذكر نوع البيانات (موظفين، رواتب، أسماء...).",
    en: "Couldn't link your question to a table — try mentioning the data type (employees, salaries, names...).",
  },
  "ask.noTableReason.table_not_in_schema": {
    ar: "حدّد الذكاء الاصطناعي جدولاً غير موجود فعلياً في النظام المتصل.",
    en: "AI identified a table that doesn't exist in the connected system.",
  },
  "ask.noTableReason.api_key_missing": {
    ar: "مفتاح Gemini API غير مُعدّ — أضفه من إعدادات الصلاحيات ثم أعد المحاولة.",
    en: "Gemini API key is not configured — add it in Permissions settings and try again.",
  },
  "ask.noTableReason.quota": { ar: "تم تجاوز حصة Gemini مؤقتاً. جرّب بعد قليل.", en: "Gemini quota is temporarily exceeded. Try again shortly." },
  "ask.noTableReason.timeout": { ar: "انتهت مهلة الاتصال بخدمة Gemini قبل وصول الرد.", en: "The Gemini request timed out before a response arrived." },
  "ask.noTableReason.unavailable": { ar: "خدمة Gemini غير متاحة مؤقتاً.", en: "Gemini is temporarily unavailable." },
  "ask.noTableReason.network": { ar: "تعذر الوصول إلى خوادم Gemini عبر الشبكة من هذا الجهاز.", en: "This computer could not reach the Gemini servers." },
  "ask.noTableReason.ssl_certificate": { ar: "فشل التحقق من شهادة SSL عند الاتصال بـ Gemini. راجع إعدادات شهادات PHP/cURL في XAMPP.", en: "SSL certificate verification failed while connecting to Gemini. Check PHP/cURL CA settings in XAMPP." },
  "ask.noTableReason.api_key_invalid": { ar: "مفتاح Gemini مرفوض أو لا يملك الصلاحية المطلوبة.", en: "The Gemini API key was rejected or lacks the required permission." },
  "ask.noTableReason.model_not_found": { ar: "نموذج Gemini المحدد غير متاح لهذا المفتاح أو لهذه الواجهة.", en: "The configured Gemini model is unavailable for this key or API." },
  "ask.noTableReason.bad_request": { ar: "رفض Gemini صيغة الطلب المرسلة إليه.", en: "Gemini rejected the request format." },
  "ask.noTableReason.invalid_response": { ar: "وصل رد من Gemini لكن بصيغة غير صالحة للقراءة.", en: "Gemini responded, but the response format could not be parsed." },
  "ask.noTableReason.backend_error": { ar: "حدث خطأ في الخادم أثناء قراءة قاعدة البيانات. راجع سجل Laravel لمعرفة التفاصيل.", en: "A backend error occurred while reading the database. Check the Laravel log for details." },
  "ask.noTableReason.error": { ar: "حدث خطأ غير متوقع أثناء الاتصال بخدمة Gemini.", en: "An unexpected error occurred while contacting Gemini." },
  "ask.noTableHint": {
    ar: "تأكد أن النظام المختار متصل ويحتوي بيانات تخص سؤالك. الجداول المتاحة:",
    en: "Make sure the selected system is connected and holds data relevant to your question. Available tables:",
  },
  "ask.tableSuggestionPrompt": {
    ar: "ما محتوى جدول {table}؟",
    en: "What is in table {table}?",
  },
  "ask.noResults": { ar: "لم أجد أي سجل مطابق في الجدول \"{table}\".", en: 'I found no matching record in table "{table}".' },
  "ask.oneResult": { ar: "وجدت سجلاً واحداً:", en: "I found one record:" },
  "ask.multipleResults": { ar: "وجدت {count} سجلاً:", en: "I found {count} records:" },
  "ask.suggestedQuestions": { ar: "اقتراحات:", en: "Suggestions:" },
  "ask.suggestion1": {
    ar: "كم عدد الموظفين المسجلين؟",
    en: "How many employees are registered?",
  },
  "ask.suggestion2": {
    ar: "ما الجداول المتاحة في هذا النظام؟",
    en: "What tables are available in this system?",
  },
  "ask.suggestion3": {
    ar: "هل يوجد موظف باسم أحمد؟",
    en: "Is there an employee named Ahmed?",
  },
  "ask.pickTable": { ar: "اختر جدولاً:", en: "Pick a table:" },
  "ask.activeTable": { ar: "الجدول المحدد", en: "Selected table" },
  "ask.clearTableContext": { ar: "إلغاء تحديد الجدول", en: "Clear table selection" },

  // ---- system settings (inside permissions page) ----
  "settings.title": { ar: "إعدادات النظام", en: "System Settings" },
  "settings.geminiKeyLabel": { ar: "مفتاح Gemini API", en: "Gemini API Key" },
  "settings.geminiKeyHint": {
    ar: "يُستخدَم لتمكين الفهم الدلالي الذكي لمطابقة الأعمدة/الجداول ولصفحة \"اسأل عن بياناتك\". يُحفَظ في إعدادات الخادم فقط، ولا يُعرَض مجدداً بعد الحفظ.",
    en: 'Used to enable AI-based semantic matching for columns/tables and the "Ask About Your Data" page. Saved only on the server, never shown again after saving.',
  },
  "settings.geminiConfigured": { ar: "مُعدّ ✓", en: "Configured ✓" },
  "settings.geminiNotConfigured": { ar: "غير مُعدّ", en: "Not configured" },
  "settings.geminiKeyPlaceholder": { ar: "الصق مفتاح Gemini API هنا", en: "Paste your Gemini API key here" },
  "settings.save": { ar: "حفظ المفتاح", en: "Save Key" },
  "settings.saveSuccess": { ar: "تم حفظ المفتاح بنجاح.", en: "Key saved successfully." },
  "settings.saveFailed": { ar: "فشل حفظ المفتاح", en: "Failed to save key" },
  "settings.statusLoadFailed": { ar: "فشل تحميل حالة الإعدادات", en: "Failed to load settings status" },

  // ---- permissions ----
  "perm.updateFailed": { ar: "فشل التحديث", en: "Update failed" },
  "perm.editUser": { ar: "تعديل مستخدم", en: "Edit User" },
  "perm.addUser": { ar: "إضافة مستخدم", en: "Add User" },
  "perm.leaveBlankHint": { ar: "(اتركها فارغة إن لم ترد تغييرها)", en: "(leave blank to keep unchanged)" },
  "perm.pageTitle": { ar: "الصلاحيات — المستخدمون والأدوار", en: "Permissions — Users & Roles" },
  "perm.addUserBtn": { ar: "+ إضافة مستخدم", en: "+ Add User" },
  "perm.searchPlaceholder": { ar: "بحث بالاسم أو البريد...", en: "Search by name or email..." },
  "perm.disable": { ar: "تعطيل", en: "Disable" },
  "perm.enable": { ar: "تفعيل", en: "Enable" },

  // ---- login ----
  "login.subtitle": { ar: "أدخل بياناتك للدخول إلى لوحة التحكم", en: "Enter your details to access the dashboard" },
  "login.welcomeBack": { ar: "مرحباً بك مجدداً", en: "Welcome back" },
  "login.slogan": {
    ar: "منظومة الاستيراد الذكي وتحليل البيانات بواسطة الذكاء الاصطناعي",
    en: "Smart import and data-analysis platform powered by AI",
  },
  "login.feature1": { ar: "استيراد ومعالجة ملفات Excel المتقدمة", en: "Advanced Excel file import & processing" },
  "login.feature2": { ar: "ربط ذكي وتلقائي للجداول والحقول", en: "Smart, automatic table & field mapping" },
  "login.feature3": { ar: "استعلامات البيانات باللغة الطبيعية عبر Gemini AI", en: "Natural-language data queries via Gemini AI" },
  "login.rememberMe": { ar: "تذكرني", en: "Remember me" },
  "login.forgotPassword": { ar: "نسيت كلمة المرور؟", en: "Forgot password?" },
  "login.showPassword": { ar: "إظهار كلمة المرور", en: "Show password" },
  "login.hidePassword": { ar: "إخفاء كلمة المرور", en: "Hide password" },
  "login.footerNote": {
    ar: "جميع الحقوق محفوظة © Huda Elmuthefer",
    en: "All rights reserved © Huda Elmuthefer",
  },
  "login.submit": { ar: "دخول", en: "Log In" },
  "login.failed": { ar: "فشل تسجيل الدخول", en: "Login failed" },

  // ---- file browser ----
  "fb.title": { ar: "استعراض الملفات والمجلدات", en: "Browse Files and Folders" },
  "fb.availableDrives": { ar: "الأقراص المتاحة", en: "Available Drives" },
  "fb.up": { ar: "أعلى", en: "Up" },
  "fb.back": { ar: "رجوع", en: "Back" },
  "fb.forward": { ar: "تقدّم", en: "Forward" },
  "fb.refresh": { ar: "تحديث", en: "Refresh" },
  "fb.thisPc": { ar: "هذا الكمبيوتر", en: "This PC" },
  "fb.quickAccess": { ar: "وصول سريع", en: "Quick access" },
  "fb.searchPlaceholder": { ar: "بحث في المجلد...", en: "Search in folder..." },
  "fb.colName": { ar: "الاسم", en: "Name" },
  "fb.colModified": { ar: "تاريخ التعديل", en: "Date modified" },
  "fb.colType": { ar: "النوع", en: "Type" },
  "fb.colSize": { ar: "الحجم", en: "Size" },
  "fb.typeFolder": { ar: "مجلد ملفات", en: "File folder" },
  "fb.typeFile": { ar: "ملف", en: "File" },
  "fb.typeDatabase": { ar: "قاعدة بيانات", en: "Database" },
  "fb.bytes": { ar: "بايت", en: "B" },
  "fb.kb": { ar: "ك.ب", en: "KB" },
  "fb.mb": { ar: "م.ب", en: "MB" },
  "fb.gb": { ar: "ج.ب", en: "GB" },
  "fb.itemCount": { ar: "{count} عنصر", en: "{count} item(s)" },
  "fb.chooseFolder": { ar: "اختيار هذا المجلد", en: "Choose This Folder" },
  "fb.chooseFile": { ar: "اختيار هذا الملف", en: "Choose This File" },
  "fb.location.desktop": { ar: "سطح المكتب", en: "Desktop" },
  "fb.location.documents": { ar: "المستندات", en: "Documents" },
  "fb.location.downloads": { ar: "التنزيلات", en: "Downloads" },
};

const LanguageContext = createContext<LanguageContextValue | undefined>(undefined);

export function LanguageProvider({ children }: { children: ReactNode }) {
  const [lang, setLang] = useState<Lang>(() => {
    const saved = localStorage.getItem("lang");
    return saved === "en" ? "en" : "ar";
  });

  useEffect(() => {
    document.documentElement.setAttribute("lang", lang);
    document.documentElement.setAttribute("dir", lang === "ar" ? "rtl" : "ltr");
    document.title = DICTIONARY.appTitle[lang];
    localStorage.setItem("lang", lang);
  }, [lang]);

  function toggleLang() {
    setLang((l) => (l === "ar" ? "en" : "ar"));
  }

  function t(key: string, params?: Record<string, string | number>): string {
    const template = DICTIONARY[key]?.[lang] ?? key;
    return params ? interpolate(template, params) : template;
  }

  return <LanguageContext.Provider value={{ lang, toggleLang, t }}>{children}</LanguageContext.Provider>;
}

export function useLanguage(): LanguageContextValue {
  const ctx = useContext(LanguageContext);
  if (!ctx) throw new Error("useLanguage must be used within LanguageProvider");
  return ctx;
}
