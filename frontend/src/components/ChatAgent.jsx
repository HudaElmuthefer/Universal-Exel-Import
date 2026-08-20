import { useEffect, useRef, useState } from "react";
import { api } from "../api/client";
import { useLanguage } from "../context/LanguageContext";

export default function ChatAgent() {
  const { t } = useLanguage();
  const [systems, setSystems] = useState([]);
  const [systemId, setSystemId] = useState("");
  const [messages, setMessages] = useState([
    {
      role: "assistant",
      text: "مرحباً، اختر النظام ثم اسأل عن بياناتك. سأفحص مخطط قاعدة البيانات كاملاً وأذكر الجداول التي اعتمدت عليها.",
      sources: [],
    },
  ]);
  const [question, setQuestion] = useState("");
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const chatRef = useRef(null);

  useEffect(() => {
    api.get("/target-systems")
      .then((data) => setSystems(Array.isArray(data) ? data : []))
      .catch(() => setSystems([]));
  }, []);

  useEffect(() => {
    const el = chatRef.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, [messages, loading]);

  async function sendQuestion() {
    const clean = question.trim();
    if (!clean || loading) return;

    if (!systemId) {
      setError("اختاري النظام الهدف أولاً.");
      return;
    }

    setError("");
    setQuestion("");
    setLoading(true);
    setMessages((old) => [...old, { role: "user", text: clean, sources: [] }]);

    try {
      const response = await api.post("/query/ask", {
        target_system_id: Number(systemId),
        question: clean,
      });

      if (response?.agent_version !== "full-schema-v17") {
        throw new Error("تم استلام استجابة من Backend قديم. شغّلي run.bat الخاص بهذه النسخة.");
      }

      if (typeof response.answer !== "string" || !response.answer.trim()) {
        throw new Error("Full Schema Agent لم يُرجع إجابة صالحة.");
      }

      setMessages((old) => [
        ...old,
        {
          role: "assistant",
          text: response.answer.trim(),
          sources: Array.isArray(response.sources) ? response.sources : [],
        },
      ]);
    } catch (e) {
      const message = e instanceof Error ? e.message : "حدث خطأ أثناء تنفيذ السؤال.";
      setError(message);
      setMessages((old) => [
        ...old,
        { role: "assistant", text: message, sources: [] },
      ]);
    } finally {
      setLoading(false);
    }
  }

  function onKeyDown(event) {
    if (event.key === "Enter" && !event.shiftKey) {
      event.preventDefault();
      sendQuestion();
    }
  }

  return (
    <div className="ask-page">
      <div className="ask-container">
        <header className="ask-header">
          <div className="ask-header-icon" aria-hidden="true">✦</div>
          <div>
            <h1>{t("ask.pageTitle")}</h1>
            <p className="ask-header-subtitle">
              اسأل عن كامل قاعدة البيانات — يتم تحليل جميع الجداول والعلاقات بصورة Read-Only.
            </p>
          </div>
        </header>

        <div className="ask-toolbar">
          <label className="ask-toolbar-label">
            <span>{t("ei.targetSystem")}</span>
            <select
              className="ask-toolbar-select"
              value={systemId}
              onChange={(event) => setSystemId(event.target.value)}
            >
              <option value="">{t("common.selectPlaceholder")}</option>
              {systems.map((system) => (
                <option key={system.id} value={system.id}>{system.name}</option>
              ))}
            </select>
          </label>
        </div>

        {error && <div className="alert error ask-alert">{error}</div>}

        <div className="ask-runtime-status">
          <span className={`ask-status-pill ${systemId ? "is-ready" : "is-idle"}`}>
            <span className="ask-status-dot" />
            {systemId ? "Full DB Schema Agent جاهز" : "اختر قاعدة البيانات"}
          </span>
        </div>

        <div className="ask-chat" ref={chatRef} role="log" aria-live="polite">
          {messages.map((message, index) => (
            <div key={index} className={`chat-row chat-row--${message.role === "user" ? "user" : "agent"}`}>
              {message.role !== "user" && (
                <div className="chat-avatar chat-avatar--agent" aria-hidden="true">AI</div>
              )}

              <div className="chat-bubble-wrap">
                <div className={`chat-bubble chat-bubble--${message.role === "user" ? "user" : "agent"}${index === 0 ? " chat-bubble--welcome" : ""}`}>
                  <div className="chat-bubble-text">{message.text}</div>
                </div>

                {message.sources?.length > 0 && (
                  <div className="chat-source-list">
                    <span className="chat-source-label">الجداول المصدرية:</span>
                    {message.sources.map((source) => (
                      <span className="chat-source-chip" key={source}>{source}</span>
                    ))}
                  </div>
                )}
              </div>
            </div>
          ))}

          {loading && (
            <div className="chat-row chat-row--agent">
              <div className="chat-avatar chat-avatar--agent">AI</div>
              <div className="chat-bubble chat-bubble--agent">
                جاري تحليل كامل المخطط والعلاقات…
              </div>
            </div>
          )}
        </div>

        <div className="ask-composer">
          <div className="ask-input-row">
            <textarea
              className="ask-input"
              value={question}
              onChange={(event) => setQuestion(event.target.value)}
              onKeyDown={onKeyDown}
              placeholder="اكتب سؤالك عن أي بيانات في النظام…"
              rows={1}
              disabled={loading}
            />
            <button
              type="button"
              className="ask-send-btn"
              onClick={sendQuestion}
              disabled={loading || !question.trim()}
              aria-label="إرسال"
            >
              {loading ? "…" : "↑"}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
