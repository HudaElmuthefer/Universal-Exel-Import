import { useState } from "react";
import { useLanguage } from "../context/LanguageContext";
import type { SplitRule } from "../types";
import { splitColumnValue } from "../utils/arabicNameSplit";

interface Props {
  excelColumn: string;
  columnIndex: number;
  targetFieldNames: string[];
  sampleRows: string[][];
  existingRule?: SplitRule;
  onApply: (rule: SplitRule) => void;
  onClose: () => void;
}

type Mode = "delimiter" | "positions";

export default function SplitColumnModal({
  excelColumn,
  columnIndex,
  targetFieldNames,
  sampleRows,
  existingRule,
  onApply,
  onClose,
}: Props) {
  const { t } = useLanguage();

  const [mode, setMode] = useState<Mode>(existingRule?.positions ? "positions" : "delimiter");
  const [delimiter, setDelimiter] = useState(existingRule?.delimiter ?? " ");
  const [arabicNameAware, setArabicNameAware] = useState(existingRule?.arabic_name_aware ?? true);
  const [positions, setPositions] = useState<number[]>(existingRule?.positions ?? []);
  const [fields, setFields] = useState<string[]>(existingRule?.fields ?? ["", ""]);

  function updateField(i: number, value: string) {
    setFields((prev) => prev.map((f, idx) => (idx === i ? value : f)));
  }

  function addField() {
    setFields((prev) => [...prev, ""]);
  }

  function removeField(i: number) {
    setFields((prev) => prev.filter((_, idx) => idx !== i));
  }

  function addPosition() {
    setPositions((prev) => [...prev, 1]);
  }

  function updatePosition(i: number, value: number) {
    setPositions((prev) => prev.map((p, idx) => (idx === i ? value : p)));
  }

  function removePosition(i: number) {
    setPositions((prev) => prev.filter((_, idx) => idx !== i));
  }

  const previewSamples = sampleRows.slice(0, 3).map((row) => row[columnIndex] ?? "");
  const canApply = fields.every((f) => f.trim() !== "") && fields.length >= 2;

  function handleApply() {
    if (!canApply) return;
    onApply({
      fields,
      delimiter: mode === "delimiter" ? delimiter : null,
      positions: mode === "positions" ? positions : null,
      arabic_name_aware: mode === "delimiter" && delimiter === " " ? arabicNameAware : false,
    });
  }

  return (
    <div className="modal-overlay" onClick={onClose}>
      <div className="modal-box" onClick={(e) => e.stopPropagation()}>
        <div className="modal-header">
          <strong>
            {t("split.title")}: {excelColumn}
          </strong>
          <button className="link-button" onClick={onClose}>
            ✕
          </button>
        </div>

        <div className="modal-body">
          <div className="form-grid">
            <label>
              {t("split.modeLabel")}
              <select value={mode} onChange={(e) => setMode(e.target.value as Mode)}>
                <option value="delimiter">{t("split.modeDelimiter")}</option>
                <option value="positions">{t("split.modePositions")}</option>
              </select>
            </label>

            {mode === "delimiter" ? (
              <>
                <label>
                  {t("split.delimiterLabel")}
                  <input value={delimiter} onChange={(e) => setDelimiter(e.target.value)} placeholder={t("split.delimiterPlaceholder")} />
                </label>
                {delimiter === " " && (
                  <label className="full-width" style={{ flexDirection: "row", alignItems: "center", gap: 8 }}>
                    <input
                      type="checkbox"
                      checked={arabicNameAware}
                      onChange={(e) => setArabicNameAware(e.target.checked)}
                    />
                    {t("split.arabicNameAware")}
                  </label>
                )}
              </>
            ) : (
              <div className="full-width">
                <p className="subtitle">{t("split.positionsHint")}</p>
                {positions.map((p, i) => (
                  <div key={i} style={{ display: "flex", gap: 8, alignItems: "center", marginBottom: 6 }}>
                    <input
                      type="number"
                      value={p}
                      min={1}
                      onChange={(e) => updatePosition(i, Number(e.target.value))}
                      style={{ width: 100 }}
                    />
                    <button className="link-button" onClick={() => removePosition(i)}>
                      {t("split.removePosition")}
                    </button>
                  </div>
                ))}
                <button className="button-secondary" onClick={addPosition}>
                  {t("split.addPosition")}
                </button>
              </div>
            )}

            <div className="full-width">
              <p className="subtitle">{t("split.fieldsHint")}</p>
              {fields.map((f, i) => (
                <div key={i} style={{ display: "flex", gap: 8, alignItems: "center", marginBottom: 6 }}>
                  <select value={f} onChange={(e) => updateField(i, e.target.value)} style={{ flex: 1 }}>
                    <option value="">{t("common.selectPlaceholder")}</option>
                    {targetFieldNames.map((tf) => (
                      <option key={tf} value={tf}>
                        {tf}
                      </option>
                    ))}
                  </select>
                  {fields.length > 2 && (
                    <button className="link-button" onClick={() => removeField(i)}>
                      {t("split.removeField")}
                    </button>
                  )}
                </div>
              ))}
              <button className="button-secondary" onClick={addField}>
                {t("split.addField")}
              </button>
            </div>
          </div>

          <h3 style={{ marginTop: 16 }}>{t("split.previewTitle")}</h3>
          <table className="data-table">
            <thead>
              <tr>
                <th>{t("split.sourceValue")}</th>
                {fields.map((f, i) => (
                  <th key={i}>{f || t("common.selectPlaceholder")}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {previewSamples.map((sample, rowIdx) => {
                const parts = splitColumnValue(sample, mode, delimiter, positions, arabicNameAware);
                return (
                  <tr key={rowIdx}>
                    <td>{sample}</td>
                    {fields.map((_, i) => (
                      <td key={i}>{parts[i] ?? "—"}</td>
                    ))}
                  </tr>
                );
              })}
              {previewSamples.length === 0 && (
                <tr>
                  <td colSpan={fields.length + 1}>{t("common.noContent")}</td>
                </tr>
              )}
            </tbody>
          </table>
        </div>

        <div className="modal-footer">
          <button className="button-secondary" onClick={onClose}>
            {t("common.cancel")}
          </button>
          <button onClick={handleApply} disabled={!canApply}>
            {t("split.apply")}
          </button>
        </div>
      </div>
    </div>
  );
}
