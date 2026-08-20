import bannerImg from "../assets/banner.png";
import { useLanguage } from "../context/LanguageContext";

export default function GlobalBanner() {
  const { t } = useLanguage();

  return (
    <div className="global-banner" role="banner" aria-label={t("appTitle")}>
      <img src={bannerImg} alt="" className="global-banner-backdrop" aria-hidden="true" />
      <div className="global-banner-shade" aria-hidden="true" />
      <div className="global-banner-inner">
        <img src={bannerImg} alt={t("appTitle")} className="global-banner-image" />
      </div>
    </div>
  );
}
