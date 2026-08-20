import { useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { api } from "../api/client"; // 👈 استخدام ملف الـ API الخاص بمشروعك بدلاً من axios
import ButtonSpinner from "../components/ButtonSpinner";
import { useLanguage } from "../context/LanguageContext";

export default function ForgotPassword() {
  const { t } = useLanguage();
  const navigate = useNavigate();

  // الحالات (States)
  const [step, setStep] = useState<1 | 2>(1); // 1 = طلب الرمز, 2 = إدخال الرمز كلمة المرور
  const [email, setEmail] = useState("");
  const [code, setCode] = useState("");
  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  // 1. الخطوة الأولى: إرسال طلب رمز التحقق
  async function handleSendCode(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setSuccess(null);
    setLoading(true);

    try {
      // 👈 استخدام api بدلاً من axios
      const response = await api.post("/forgot-password", { email });
      
      setSuccess(response.data?.message || "تم إرسال رمز التحقق إلى بريدك الإلكتروني بنجاح.");
      setStep(2); // الانتقال للخطوة الثانية (تأكيد الرمز)
    } catch (err: any) {
      if (err.response?.data?.message) {
        setError(err.response.data.message);
      } else {
        setError(err.message || "حدث خطأ أثناء إرسال البريد، يرجى التأكد من تشغيل الخادم.");
      }
    } finally {
      setLoading(false);
    }
  }

  // 2. الخطوة الثانية: تأكيد الرمز وتغيير كلمة المرور
  async function handleResetPassword(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setSuccess(null);
    setLoading(true);

    try {
      // 👈 استخدام api بدلاً من axios
      const response = await api.post("/reset-password", {
        email,
        code,
        password,
        password_confirmation: passwordConfirmation,
      });

      setSuccess(response.data?.message || "تم إعادة تعيين كلمة المرور بنجاح!");
      setTimeout(() => {
        navigate("/login"); // التوجيه لصفحة الدخول بعد النجاح
      }, 2000);
    } catch (err: any) {
      if (err.response?.data?.message) {
        setError(err.response.data.message);
      } else {
        setError("رمز التحقق غير صحيح أو كلمة المرور غير متطابقة.");
      }
    } finally {
      setLoading(false);
    }
  }

  return (
    <div className="centered-page">
      <div className="card about-card" style={{ maxWidth: "420px", width: "100%" }}>
        <h2 className="login-heading" style={{ marginBottom: "0.5rem" }}>
          {t("login.forgotPassword")}
        </h2>
        
        <p className="subtitle login-subheading" style={{ marginBottom: "1.5rem" }}>
          {step === 1 
            ? "أدخل بريدك الإلكتروني ليصلك رمز التحقق" 
            : "أدخل رمز التحقق المكون من 6 أرقام وكلمة المرور الجديدة"}
        </p>

        {error && <div className="alert error" style={{ marginBottom: "1rem" }}>{error}</div>}
        {success && <div className="alert success" style={{ marginBottom: "1rem" }}>{success}</div>}

        {/* --- الخطوة الأولى: طلب الرمز --- */}
        {step === 1 && (
          <form onSubmit={handleSendCode}>
            <label className="login-field-label" htmlFor="reset-email">
              {t("common.emailAddress")}
            </label>
            <div className="login-input-wrap" style={{ marginBottom: "1.5rem" }}>
              <span className="login-input-icon" aria-hidden="true">✉️</span>
              <input
                id="reset-email"
                type="email"
                className="login-input"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                required
                placeholder="name@example.com"
              />
            </div>

            <button type="submit" className="login-submit-btn" disabled={loading}>
              {loading ? <><ButtonSpinner /> {t("common.loading")}</> : "إرسال رمز التحقق"}
            </button>
          </form>
        )}

        {/* --- الخطوة الثانية: إدخال الرمز وكلمة المرور الجديدة --- */}
        {step === 2 && (
          <form onSubmit={handleResetPassword}>
            <label className="login-field-label">رمز التحقق (6 أرقام)</label>
            <div className="login-input-wrap" style={{ marginBottom: "1rem" }}>
              <span className="login-input-icon" aria-hidden="true">🔑</span>
              <input
                type="text"
                maxLength={6}
                className="login-input"
                value={code}
                onChange={(e) => setCode(e.target.value)}
                required
                placeholder="123456"
              />
            </div>

            <label className="login-field-label">كلمة المرور الجديدة</label>
            <div className="login-input-wrap" style={{ marginBottom: "1rem" }}>
              <span className="login-input-icon" aria-hidden="true">🔒</span>
              <input
                type="password"
                className="login-input"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                required
                placeholder="********"
              />
            </div>

            <label className="login-field-label">تأكيد كلمة المرور الجديدة</label>
            <div className="login-input-wrap" style={{ marginBottom: "1.5rem" }}>
              <span className="login-input-icon" aria-hidden="true">🔒</span>
              <input
                type="password"
                className="login-input"
                value={passwordConfirmation}
                onChange={(e) => setPasswordConfirmation(e.target.value)}
                required
                placeholder="********"
              />
            </div>

            <button type="submit" className="login-submit-btn" disabled={loading}>
              {loading ? <><ButtonSpinner /> {t("common.loading")}</> : "تحديث كلمة المرور"}
            </button>
          </form>
        )}

        <div style={{ marginTop: "1.5rem", textAlign: "center" }}>
          <Link to="/login" className="login-forgot-link">
            ← العودة لتسجيل الدخول
          </Link>
        </div>
      </div>
    </div>
  );
}