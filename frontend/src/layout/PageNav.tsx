import { NavLink } from "react-router-dom";
import { useLanguage } from "../context/LanguageContext";

const NAV_ITEMS = [
  { to: "/", labelKey: "home", icon: "🏠", end: true },
  { to: "/systems", labelKey: "chooseSystem", icon: "🖥️", end: false },
  { to: "/import", labelKey: "excelImport", icon: "📊", end: false },
  { to: "/ask", labelKey: "askData", icon: "💬", end: false },
  { to: "/permissions", labelKey: "permissions", icon: "🔐", end: false },
] as const;

/**
 * Horizontal pill-button navigation shared by every page (it sits directly
 * above the Living Agent on Home, and above whatever each other page
 * renders). Wraps onto a second line on narrow screens instead of needing a
 * separate mobile drawer.
 */
export default function PageNav() {
  const { t } = useLanguage();

  return (
    <nav className="page-nav" aria-label={t("nav.mainNav")}>
      {NAV_ITEMS.map((item) => (
        <NavLink
          key={item.to}
          to={item.to}
          end={item.end}
          className={({ isActive }) => `page-nav-link${isActive ? " active" : ""}`}
        >
          <span className="page-nav-icon" aria-hidden="true">{item.icon}</span>
          {t(item.labelKey)}
        </NavLink>
      ))}
    </nav>
  );
}
