// In-memory handoff for a File object between Home and ExcelImport.
// A File cannot be passed through a route/URL, so it is parked here and
// consumed once by the next page that asks for it.
let pendingFile: File | null = null;

export function setPendingFile(file: File): void {
  pendingFile = file;
}

export function takePendingFile(): File | null {
  const file = pendingFile;
  pendingFile = null;
  return file;
}
