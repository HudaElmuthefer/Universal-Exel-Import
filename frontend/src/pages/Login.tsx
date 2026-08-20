import { useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { api, setToken, setUser } from "../api/client";
import ButtonSpinner from "../components/ButtonSpinner";
import { useLanguage } from "../context/LanguageContext";
import loginHeroImg from "../assets/login-hero.png";

interface LoginResponse {
  token: string;
  user: { id: number; name: string; email: string; roles: string[] };
}

function BrandMark() {
  return (
    <svg className="login-logo" viewBox="0 0 32 32" aria-hidden="true">
      <defs>
        <linearGradient id="loginBrandGrad" x1="0%" y1="0%" x2="100%" y2="100%">
          <stop offset="0%" stopColor="#2563eb" />
          <stop offset="100%" stopColor="#22d3ee" />
        </linearGradient>
      </defs>
      <rect width="32" height="32" rx="9" fill="url(#loginBrandGrad)" />
      <path d="M8 11h16v2H8v-2zm0 5h11v2H8v-2zm0 5h14v2H8v-2z" fill="#fff" opacity="0.95" />
      <circle cx="23" cy="19" r="4" fill="#fff" opacity="0.95" />
      <path d="M21.5 19l1.2 1.2 2.8-2.8" stroke="#2563eb" strokeWidth="1.4" fill="none" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

export default function Login() {
  const { t } = useLanguage();
  const [email, setEmail] = useState("admin@local.test");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const navigate = useNavigate();

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setLoading(true);
    try {
      const result = await api.post<LoginResponse>("/login", { email, password });
      setToken(result.token);
      setUser({ id: result.user.id, name: result.user.name, email: result.user.email });
      navigate("/");
    } catch (err) {
      setError(err instanceof Error ? err.message : t("login.failed"));
    } finally {
      setLoading(false);
    }
  }

  return (
    <div className="login-screen">
      <div className="login-branding">
        <div className="login-branding-inner">
          <img className="login-hero-image" src={loginHeroImg} alt={t("appTitle")} />
        </div>
      </div>

      <div className="login-form-side">
        <form className="card login-form-card" onSubmit={handleSubmit}>
          <div className="login-form-logo">
            <BrandMark />
          </div>
          <h2 className="login-heading">{t("login.welcomeBack")}</h2>
          <p className="subtitle login-subheading">{t("login.subtitle")}</p>

          {error && <div className="alert error">{error}</div>}

          <label className="login-field-label" htmlFor="login-email">
            {t("common.emailAddress")}
          </label>
          <div className="login-input-wrap">
            <span className="login-input-icon" aria-hidden="true">
              ✉️
            </span>
            <input
              id="login-email"
              type="email"
              className="login-input"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              required
              autoComplete="email"
            />
          </div>

          <label className="login-field-label" htmlFor="login-password">
            {t("common.password")}
          </label>
          <div className="login-input-wrap">
            <span className="login-input-icon" aria-hidden="true">
              🔒
            </span>
            <input
              id="login-password"
              type={showPassword ? "text" : "password"}
              className="login-input"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              required
              autoComplete="current-password"
            />
            <button
              type="button"
              className="login-input-toggle"
              onClick={() => setShowPassword((s) => !s)}
              aria-label={showPassword ? t("login.hidePassword") : t("login.showPassword")}
              title={showPassword ? t("login.hidePassword") : t("login.showPassword")}
            >
              {showPassword ? "🙈" : "👁️"}
            </button>
          </div>

          <div className="login-row-between">
            <label className="login-remember">
              <input type="checkbox" />
              {t("login.rememberMe")}
            </label>
            
            {/* التعديل هنا: استخدام Link للتوجه إلى صفحة نسيت كلمة المرور */}
            <Link to="/forgot-password" className="login-forgot-link">
              {t("login.forgotPassword")}
            </Link>
          </div>

          <button type="submit" className="login-submit-btn" disabled={loading}>
            {loading ? (
              <>
                <ButtonSpinner /> {t("common.loading")}
              </>
            ) : (
              t("login.submit")
            )}
          </button>

          <p className="login-footer-note">{t("login.footerNote")}</p>
        </form>
      </div>

      <footer className="copyright-bar login-copyright-bar">
        {t("copyright")} · <Link to="/about" className="login-about-link">{t("about.linkLabel")}</Link>
      </footer>
    </div>
  );
}