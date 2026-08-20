import { useEffect, useRef, useState } from "react";
import { NavLink, useNavigate } from "react-router-dom";
import { useTheme } from "../context/ThemeContext";
import { useLanguage } from "../context/LanguageContext";
import { api, clearToken, getUser, setUser } from "../api/client";

interface MeResponse {
  id: number;
  name: string;
  email: string;
}

const NAV_ITEMS = [
  { to: "/", labelKey: "home", end: true },
  { to: "/systems", labelKey: "chooseSystem", end: false },
  { to: "/import", labelKey: "excelImport", end: false },
  { to: "/ask", labelKey: "askData", end: false },
  { to: "/permissions", labelKey: "permissions", end: false },
] as const;

function BrandMark() {
  return (
    <svg className="top-bar-logo" viewBox="0 0 32 32" aria-hidden="true">
      <defs>
        <linearGradient id="brandGrad" x1="0%" y1="0%" x2="100%" y2="100%">
          <stop offset="0%" stopColor="#2563eb" />
          <stop offset="100%" stopColor="#22d3ee" />
        </linearGradient>
      </defs>
      <rect width="32" height="32" rx="9" fill="url(#brandGrad)" />
      <path
        d="M8 11h16v2H8v-2zm0 5h11v2H8v-2zm0 5h14v2H8v-2z"
        fill="#fff"
        opacity="0.95"
      />
      <circle cx="23" cy="19" r="4" fill="#fff" opacity="0.95" />
      <path d="M21.5 19l1.2 1.2 2.8-2.8" stroke="#2563eb" strokeWidth="1.4" fill="none" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function UserIcon() {
  return (
    <svg className="top-bar-user-icon" viewBox="0 0 20 20" aria-hidden="true">
      <circle cx="10" cy="7" r="3.5" fill="currentColor" />
      <path d="M4 17c0-3.3 2.7-6 6-6s6 2.7 6 6" fill="currentColor" />
    </svg>
  );
}

export default function TopBar() {
  const navigate = useNavigate();
  const { theme, toggleTheme } = useTheme();
  const { lang, toggleLang, t } = useLanguage();
  const [menuOpen, setMenuOpen] = useState(false);
  const menuRef = useRef<HTMLDivElement>(null);

  const cachedUser = getUser();
  const [userName, setUserName] = useState(cachedUser?.name ?? "");
  const [userEmail, setUserEmail] = useState(cachedUser?.email ?? "");

  useEffect(() => {
    if (cachedUser?.name) return;
    api
      .get<MeResponse>("/user")
      .then((user) => {
        setUser({ id: user.id, name: user.name, email: user.email });
        setUserName(user.name);
        setUserEmail(user.email);
      })
      .catch(() => {});
  }, [cachedUser?.name]);

  useEffect(() => {
    function onDocClick(e: MouseEvent) {
      if (menuRef.current && !menuRef.current.contains(e.target as Node)) {
        setMenuOpen(false);
      }
    }
    if (menuOpen) document.addEventListener("mousedown", onDocClick);
    return () => document.removeEventListener("mousedown", onDocClick);
  }, [menuOpen]);

  function handleLogout() {
    clearToken();
    window.location.href = "/login";
  }

  const displayName = userName || t("home.guest");

  return (
    <header className="top-bar">
      <div className="top-bar-inner">
        <button
          type="button"
          className="top-bar-brand"
          onClick={() => navigate("/")}
          title={t("home")}
        >
          <BrandMark />
          <div className="top-bar-brand-text">
            <span className="top-bar-brand-title">{t("appTitle")}</span>
          </div>
        </button>

        <nav className="top-bar-nav" aria-label={t("nav.mainNav")}>
          {NAV_ITEMS.map((item) => (
            <NavLink
              key={item.to}
              to={item.to}
              end={item.end}
              className={({ isActive }) => `top-bar-nav-link${isActive ? " active" : ""}`}
            >
              {t(item.labelKey)}
            </NavLink>
          ))}
        </nav>

        <div className="top-bar-actions">
          <button
            type="button"
            className="top-bar-action-btn"
            onClick={toggleLang}
            title={lang === "ar" ? "English" : "العربية"}
            aria-label={lang === "ar" ? "Switch to English" : "التبديل إلى العربية"}
          >
            {lang === "ar" ? "EN" : "AR"}
          </button>
          <button
            type="button"
            className="top-bar-action-btn top-bar-action-btn--icon"
            onClick={toggleTheme}
            title={theme === "dark" ? t("nav.lightMode") : t("nav.darkMode")}
            aria-label={theme === "dark" ? t("nav.lightMode") : t("nav.darkMode")}
          >
            {theme === "dark" ? "☀️" : "🌙"}
          </button>

          <div className="top-bar-profile" ref={menuRef}>
            <button
              type="button"
              className="top-bar-profile-trigger"
              onClick={() => setMenuOpen((o) => !o)}
              aria-expanded={menuOpen}
              aria-haspopup="menu"
            >
              <span className="top-bar-avatar top-bar-avatar--icon" aria-hidden="true">
                <UserIcon />
              </span>
              <span className="top-bar-profile-name">{displayName}</span>
              <span className="top-bar-profile-chevron" aria-hidden="true">
                ▾
              </span>
            </button>
            {menuOpen && (
              <div className="top-bar-profile-menu" role="menu">
                <div className="top-bar-profile-menu-header">
                  <span className="top-bar-profile-menu-name">{displayName}</span>
                  {userEmail && <span className="top-bar-profile-menu-email">{userEmail}</span>}
                </div>
                <button type="button" className="top-bar-profile-menu-item" role="menuitem" onClick={() => { setMenuOpen(false); navigate("/"); }}>
                  {t("home")}
                </button>
                <button type="button" className="top-bar-profile-menu-item top-bar-profile-menu-item--danger" role="menuitem" onClick={handleLogout}>
                  {t("logout")}
                </button>
              </div>
            )}
          </div>
        </div>
      </div>
    </header>
  );
}
