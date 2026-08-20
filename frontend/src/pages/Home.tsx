import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { api, getUser, setUser } from "../api/client";
import { useLanguage } from "../context/LanguageContext";

interface MeResponse {
  id: number;
  name: string;
  email: string;
}

const DASHBOARD_ACTIONS = [
  {
    to: "/systems",
    icon: "🖥️",
    accent: "cyan",
    titleKey: "chooseSystem",
    descKey: "home.cardSystemsDesc",
    pillKey: "home.cardSystemsAction",
  },
  {
    to: "/import",
    icon: "📊",
    accent: "primary",
    titleKey: "excelImport",
    descKey: "home.cardImportDesc",
    pillKey: "home.cardImportAction",
  },
  {
    to: "/ask",
    icon: "💬",
    accent: "purple",
    titleKey: "askData",
    descKey: "home.cardAskDesc",
    pillKey: "home.cardAskAction",
  },
  {
    to: "/permissions",
    icon: "🔐",
    accent: "success",
    titleKey: "permissions",
    descKey: "home.cardPermissionsDesc",
    pillKey: "home.cardPermissionsAction",
  },
] as const;

export default function Home() {
  const { t } = useLanguage();
  const [userName, setUserName] = useState(() => getUser()?.name ?? "");

  useEffect(() => {
    const cached = getUser();
    if (cached?.name) {
      setUserName(cached.name);
      return;
    }

    api
      .get<MeResponse>("/user")
      .then((user) => {
        setUser({ id: user.id, name: user.name, email: user.email });
        setUserName(user.name);
      })
      .catch(() => {});
  }, []);

  const displayName = userName || t("home.guest");

  return (
    <div className="page home-page">
      <section className="home-welcome home-animate-in" aria-label={t("home.welcomeSection")}>
        <p className="home-welcome-kicker">{t("home.kicker")}</p>
        <h1 className="home-welcome-title">{t("home.welcome", { name: displayName })}</h1>
        <p className="home-welcome-desc">{t("home.welcomeDesc")}</p>
      </section>

      <section className="home-dashboard" aria-label={t("home.quickActions")}>
        <h2 className="home-section-title">{t("home.quickActions")}</h2>
        <div className="dashboard-grid">
          {DASHBOARD_ACTIONS.map((action, index) => (
            <Link
              key={action.to}
              to={action.to}
              className={`dashboard-card dashboard-card--${action.accent} home-animate-in home-animate-delay-${index + 1}`}
            >
              <div className="dashboard-card-icon" aria-hidden="true">
                {action.icon}
              </div>
              <div className="dashboard-card-body">
                <h3>{t(action.titleKey)}</h3>
                <p>{t(action.descKey)}</p>
                <span className="pill-btn">{t(action.pillKey)}</span>
              </div>
            </Link>
          ))}
        </div>
      </section>
    </div>
  );
}
