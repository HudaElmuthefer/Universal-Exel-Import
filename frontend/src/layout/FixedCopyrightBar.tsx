import { Link } from "react-router-dom";
import { useLanguage } from "../context/LanguageContext";

export default function FixedCopyrightBar() {
  const { t } = useLanguage();
  return (
    <footer className="copyright-bar">
      {t("copyright")} · <Link to="/about" className="login-about-link">{t("about.linkLabel")}</Link>
    </footer>
  );
}
