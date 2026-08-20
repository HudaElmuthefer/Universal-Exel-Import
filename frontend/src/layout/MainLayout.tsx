import { Outlet } from "react-router-dom";
import TopBar from "./TopBar";
import GlobalBanner from "./GlobalBanner";
import FixedCopyrightBar from "./FixedCopyrightBar";

export default function MainLayout() {
  return (
    <div className="app-shell">
      <TopBar />
      <GlobalBanner />
      <main className="main-content">
        <Outlet />
      </main>
      <FixedCopyrightBar />
    </div>
  );
}
