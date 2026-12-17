import { Outlet } from "react-router-dom";
import TopBar from "./TopBar";
import PageNav from "./PageNav";
import FixedCopyrightBar from "./FixedCopyrightBar";

export default function MainLayout() {
  return (
    <div className="app-shell">
      <TopBar />
      <PageNav />
      <main className="main-content">
        <Outlet />
      </main>
      <FixedCopyrightBar />
    </div>
  );
}
