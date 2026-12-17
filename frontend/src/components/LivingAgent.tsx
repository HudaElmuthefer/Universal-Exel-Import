import { useCallback, useEffect, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import { getUser } from "../api/client";
import { useLanguage } from "../context/LanguageContext";
import { setPendingFile } from "../utils/pendingFile";
import { playAware, playError, playGulp, playSuccess, playThinking, unlockAudio } from "../utils/agentSounds";
import "./living-agent.css";

type AgentState = "idle" | "attention" | "receiving" | "analyzing";

const ACCEPTED_EXTENSIONS = [".xlsx", ".xls", ".csv"];
const RECEIVING_DURATION_MS = 900;
const ANALYZING_HANDOFF_MS = 500;
const ERROR_MESSAGE_DURATION_MS = 4000;
const NEURAL_JITTER_INTERVAL_MS = 2200;
const SWALLOW_DURATION_MS = 600;
// How far the blob can be pulled toward the cursor, and how large an area
// around the stage starts pulling it at all (relative to the stage size).
const MAGNET_MAX_PX = 26;
const MAGNET_INFLUENCE_FACTOR = 2.5;
const DIRECT_HOVER_FACTOR = 0.55;

// Neural-activity percentage shown per state; a small live jitter is layered on top.
const NEURAL_ACTIVITY_BASE: Record<AgentState, number> = {
  idle: 12,
  attention: 46,
  receiving: 74,
  analyzing: 97,
};

function hasAcceptedExtension(fileName: string): boolean {
  const lower = fileName.toLowerCase();
  return ACCEPTED_EXTENSIONS.some((ext) => lower.endsWith(ext));
}

function prefersReducedMotion(): boolean {
  try {
    return window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  } catch {
    return false;
  }
}

export default function LivingAgent() {
  const { t } = useLanguage();
  const navigate = useNavigate();
  const fileInputRef = useRef<HTMLInputElement>(null);
  const stageRef = useRef<HTMLDivElement>(null);
  const dragCounterRef = useRef(0);
  const timersRef = useRef<number[]>([]);

  const [agentState, setAgentState] = useState<AgentState>("idle");
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [neuralJitter, setNeuralJitter] = useState(0);
  // Magnetic pull toward the cursor while a file is being dragged over the
  // page, plus whether the cursor is directly over the entity (the clear
  // drop target gets bigger and glows instead of just being nudged).
  const [magnet, setMagnet] = useState({ x: 0, y: 0 });
  const [directHover, setDirectHover] = useState(false);
  const [swallowing, setSwallowing] = useState(false);

  const userName = getUser()?.name || t("home.guest");

  const clearPendingTimers = useCallback(() => {
    timersRef.current.forEach((id) => window.clearTimeout(id));
    timersRef.current = [];
  }, []);

  const resetMagnet = useCallback(() => {
    setMagnet({ x: 0, y: 0 });
    setDirectHover(false);
  }, []);

  const updateMagnet = useCallback((clientX: number, clientY: number) => {
    const el = stageRef.current;
    if (!el) return;
    const rect = el.getBoundingClientRect();
    const centerX = rect.left + rect.width / 2;
    const centerY = rect.top + rect.height / 2;
    const dx = clientX - centerX;
    const dy = clientY - centerY;
    const dist = Math.hypot(dx, dy);

    setDirectHover(dist < Math.min(rect.width, rect.height) * DIRECT_HOVER_FACTOR);

    if (prefersReducedMotion()) return; // feedback via glow/scale only, no movement
    if (dist < 1) {
      setMagnet({ x: 0, y: 0 });
      return;
    }
    const influenceRadius = Math.max(rect.width, rect.height) * MAGNET_INFLUENCE_FACTOR;
    const strength = Math.max(0, 1 - dist / influenceRadius);
    setMagnet({
      x: (dx / dist) * MAGNET_MAX_PX * strength,
      y: (dy / dist) * MAGNET_MAX_PX * strength,
    });
  }, []);

  const handleIncomingFile = useCallback(
    (file: File) => {
      clearPendingTimers();
      resetMagnet();

      if (!hasAcceptedExtension(file.name)) {
        setAgentState("idle");
        setErrorMessage(t("agent.bubble.invalidFile", { name: file.name }));
        playError();
        timersRef.current.push(window.setTimeout(() => setErrorMessage(null), ERROR_MESSAGE_DURATION_MS));
        return;
      }

      setErrorMessage(null);
      setAgentState("receiving");
      setSwallowing(true);
      playGulp();
      setPendingFile(file);

      timersRef.current.push(window.setTimeout(() => setSwallowing(false), SWALLOW_DURATION_MS));

      timersRef.current.push(
        window.setTimeout(() => {
          setAgentState("analyzing");
          playThinking();
          timersRef.current.push(
            window.setTimeout(() => {
              playSuccess();
              navigate("/import");
            }, ANALYZING_HANDOFF_MS)
          );
        }, RECEIVING_DURATION_MS)
      );
    },
    [clearPendingTimers, navigate, resetMagnet, t]
  );

  // Drag-and-drop targets the whole window, not a bounded drop box -- but
  // the entity itself magnetically leans toward the cursor and lights up
  // when it's the direct target, so it always reads as the obvious place to
  // drop the file.
  useEffect(() => {
    function onDragEnter(e: DragEvent) {
      if (!e.dataTransfer?.types.includes("Files")) return;
      e.preventDefault();
      const wasIdle = dragCounterRef.current === 0;
      dragCounterRef.current += 1;
      setAgentState((prev) => (prev === "idle" ? "attention" : prev));
      if (wasIdle) playAware(); // once per drag operation, not per nested dragenter
    }
    function onDragOver(e: DragEvent) {
      if (!e.dataTransfer?.types.includes("Files")) return;
      e.preventDefault();
      updateMagnet(e.clientX, e.clientY);
    }
    function onDragLeave(e: DragEvent) {
      if (!e.dataTransfer?.types.includes("Files")) return;
      e.preventDefault();
      dragCounterRef.current = Math.max(0, dragCounterRef.current - 1);
      if (dragCounterRef.current === 0) {
        setAgentState((prev) => (prev === "attention" ? "idle" : prev));
        resetMagnet();
      }
    }
    function onDrop(e: DragEvent) {
      e.preventDefault();
      dragCounterRef.current = 0;
      resetMagnet();
      const file = e.dataTransfer?.files?.[0];
      if (file) {
        handleIncomingFile(file);
      } else {
        setAgentState("idle");
      }
    }

    window.addEventListener("dragenter", onDragEnter);
    window.addEventListener("dragover", onDragOver);
    window.addEventListener("dragleave", onDragLeave);
    window.addEventListener("drop", onDrop);
    return () => {
      window.removeEventListener("dragenter", onDragEnter);
      window.removeEventListener("dragover", onDragOver);
      window.removeEventListener("dragleave", onDragLeave);
      window.removeEventListener("drop", onDrop);
    };
  }, [handleIncomingFile, resetMagnet, updateMagnet]);

  useEffect(() => clearPendingTimers, [clearPendingTimers]);

  // Browsers block audio before any user interaction -- arm it on the first
  // click or keypress anywhere on the page, then stop listening.
  useEffect(() => {
    function unlock() {
      unlockAudio();
      window.removeEventListener("click", unlock);
      window.removeEventListener("keydown", unlock);
    }
    window.addEventListener("click", unlock);
    window.addEventListener("keydown", unlock);
    return () => {
      window.removeEventListener("click", unlock);
      window.removeEventListener("keydown", unlock);
    };
  }, []);

  // Small live jitter on the neural-activity number so the card feels alive;
  // skipped under prefers-reduced-motion.
  useEffect(() => {
    if (prefersReducedMotion()) return;
    const id = window.setInterval(() => {
      setNeuralJitter(Math.round(Math.random() * 4) - 2);
    }, NEURAL_JITTER_INTERVAL_MS);
    return () => window.clearInterval(id);
  }, []);

  function handleFileInputChange(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    if (file) handleIncomingFile(file);
    e.target.value = "";
  }

  const neuralActivity = Math.min(99, Math.max(1, NEURAL_ACTIVITY_BASE[agentState] + neuralJitter));
  const bubbleText = errorMessage ?? t(`agent.bubble.${agentState}`, { name: userName });
  const blobClassName = [
    "agent-blob",
    directHover ? "agent-blob--target" : "",
    swallowing ? "agent-blob--swallow" : "",
  ]
    .filter(Boolean)
    .join(" ");

  return (
    <div className={`living-agent living-agent--${agentState}`}>
      <div className="living-agent-cards">
        <div className="living-agent-card">
          <span className="living-agent-card-label">{t("agent.neuralActivity")}</span>
          <span className="living-agent-card-value">{neuralActivity}%</span>
        </div>
        <div className="living-agent-card">
          <span className="living-agent-card-label">{t("agent.inputStatus")}</span>
          <span className="living-agent-card-value living-agent-card-value--text">
            {t(`agent.state.${agentState}.input`)}
          </span>
        </div>
        <div className="living-agent-card">
          <span className="living-agent-card-label">{t("agent.readiness")}</span>
          <span className="living-agent-card-value living-agent-card-value--text">
            {t(`agent.readiness.${agentState}`)}
          </span>
        </div>
      </div>

      <div className="living-agent-bubble" role="status" aria-live="polite">
        {bubbleText}
      </div>

      <div className="living-agent-stage" ref={stageRef}>
        <div className="agent-ring" aria-hidden="true" />
        <div
          className={blobClassName}
          aria-hidden="true"
          style={{ transform: `translate(${magnet.x}px, ${magnet.y}px)` }}
        >
          <span className="agent-face">
            <span className="agent-eye" />
            <span className="agent-eye" />
          </span>
        </div>
        <div className="agent-ring agent-ring--front" aria-hidden="true" />
        <span className="agent-ground" aria-hidden="true" />
      </div>

      <div className="living-agent-actions">
        <button
          type="button"
          className="living-agent-action living-agent-action--primary"
          onClick={() => fileInputRef.current?.click()}
        >
          <span className="living-agent-action-icon" aria-hidden="true">📊</span>
          <span className="living-agent-action-text">
            <strong>{t("agent.uploadButton.title")}</strong>
            <small>{t("agent.uploadButton.subtitle")}</small>
          </span>
        </button>
        <button
          type="button"
          className="living-agent-action living-agent-action--cyan"
          onClick={() => navigate("/systems")}
        >
          <span className="living-agent-action-icon" aria-hidden="true">🖥️</span>
          <span className="living-agent-action-text">
            <strong>{t("agent.systemsButton.title")}</strong>
            <small>{t("agent.systemsButton.subtitle")}</small>
          </span>
        </button>
        <button
          type="button"
          className="living-agent-action living-agent-action--purple"
          onClick={() => navigate("/ask")}
        >
          <span className="living-agent-action-icon" aria-hidden="true">💬</span>
          <span className="living-agent-action-text">
            <strong>{t("agent.askButton.title")}</strong>
            <small>{t("agent.askButton.subtitle")}</small>
          </span>
        </button>
      </div>

      <input
        ref={fileInputRef}
        type="file"
        accept=".xlsx,.xls,.csv"
        onChange={handleFileInputChange}
        className="living-agent-file-input"
      />
    </div>
  );
}
