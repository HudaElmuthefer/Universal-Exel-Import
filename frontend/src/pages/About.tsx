import { Link } from "react-router-dom";
import { useLanguage } from "../context/LanguageContext";

function MailIcon() {
  return (
    <svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true">
      <rect x="2" y="4" width="16" height="12" rx="2" fill="none" stroke="currentColor" strokeWidth="1.4" />
      <path d="M3 5.5l7 5 7-5" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function PhoneIcon() {
  return (
    <svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true">
      <path
        d="M5.5 3h2l1.2 3.4-1.6 1.4a9 9 0 0 0 4.1 4.1l1.4-1.6L16 11.5v2a1.5 1.5 0 0 1-1.6 1.5A11.5 11.5 0 0 1 4 5.6 1.5 1.5 0 0 1 5.5 3z"
        fill="none"
        stroke="currentColor"
        strokeWidth="1.4"
        strokeLinejoin="round"
      />
    </svg>
  );
}

function LinkedinIcon() {
  return (
    <svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true">
      <path
        d="M4.5 3.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zM3 8h3v9H3V8zm5.5 0h2.9v1.3h.1c.4-.8 1.4-1.6 2.9-1.6 3.1 0 3.7 2 3.7 4.7V17h-3v-4.4c0-1.1 0-2.4-1.5-2.4-1.5 0-1.7 1.2-1.7 2.3V17h-3V8z"
        fill="currentColor"
      />
    </svg>
  );
}

function PortfolioIcon() {
  return (
    <svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true">
      <circle cx="10" cy="10" r="7.5" fill="none" stroke="currentColor" strokeWidth="1.4" />
      <path d="M2.5 10h15" fill="none" stroke="currentColor" strokeWidth="1.4" />
      <path
        d="M10 2.5a11 11 0 0 1 3.5 7.5 11 11 0 0 1-3.5 7.5 11 11 0 0 1-3.5-7.5 11 11 0 0 1 3.5-7.5z"
        fill="none"
        stroke="currentColor"
        strokeWidth="1.4"
      />
    </svg>
  );
}

export default function About() {
  const { t } = useLanguage();

  return (
    <div className="centered-page about-page">
      <div className="card about-card">
        <h1 className="about-title">{t("about.title")}</h1>
        <p className="about-name">{t("about.name")}</p>
        <p className="about-role">{t("about.role")}</p>

        <div className="about-contact-list">
          <a className="about-contact-item" href="mailto:halmuthefer@gmail.com">
            <MailIcon />
            <span>halmuthefer@gmail.com</span>
          </a>
          <a className="about-contact-item" href="tel:+9647714097770" dir="ltr">
            <PhoneIcon />
            <span>07714097770</span>
          </a>
          <a 
            className="about-contact-item" 
            href="https://www.linkedin.com/in/huda-elmuthefer" 
            target="_blank" 
            rel="noopener noreferrer"
          >
            <LinkedinIcon />
            <span>LinkedIn Profile</span>
          </a>
          <a 
            className="about-contact-item" 
            href="https://hudaelmuthefer.github.io/huda-portfolio" 
            target="_blank" 
            rel="noopener noreferrer"
          >
            <PortfolioIcon />
            <span>Portfolio</span>
          </a>
        </div>

        <Link to="/login" className="about-back-link">
          {t("about.backToLogin")}
        </Link>
      </div>

      <footer className="copyright-bar login-copyright-bar">{t("copyright")}</footer>
    </div>
  );
}