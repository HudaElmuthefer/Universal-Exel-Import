import { Navigate, Route, BrowserRouter, Routes } from "react-router-dom";
import { isAuthenticated } from "./api/client";
import Login from "./pages/Login";
import About from "./pages/About";
import ForgotPassword from "./pages/ForgotPassword";
import Home from "./pages/Home";
import ChooseSystem from "./pages/ChooseSystem";
import ExcelImport from "./pages/ExcelImport";
import AskData from "./pages/AskData";
import Permissions from "./pages/Permissions";
import MainLayout from "./layout/MainLayout";

function RequireAuth({ children }: { children: React.ReactNode }) {
  if (!isAuthenticated()) {
    return <Navigate to="/login" replace />;
  }
  return <>{children}</>;
}

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        {/* المسارات العامة (Public Routes) */}
        <Route path="/login" element={<Login />} />
        <Route path="/about" element={<About />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />

        {/* المسارات المحمية (Protected Routes) */}
        <Route
          element={
            <RequireAuth>
              <MainLayout />
            </RequireAuth>
          }
        >
          <Route path="/" element={<Home />} />
          <Route path="/systems" element={<ChooseSystem />} />
          <Route path="/import" element={<ExcelImport />} />
          <Route path="/ask" element={<AskData />} />
          <Route path="/permissions" element={<Permissions />} />
        </Route>

        {/* المسار الاحتياطي للتوجيه عند كتابة رابط غير موجود */}
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </BrowserRouter>
  );
}