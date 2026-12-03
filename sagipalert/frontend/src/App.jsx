import { Routes, Route } from 'react-router-dom';
import { AppProvider } from './context/AppContext';
import Shell from './components/Shell';
import ProtectedRoute from './components/ProtectedRoute';
import HomePage from './pages/HomePage';
import LoginPage from './pages/LoginPage';
import RegisterPage from './pages/RegisterPage';
import ReportPage from './pages/ReportPage';
import TrackingPage from './pages/TrackingPage';
import ResidentPage from './pages/ResidentPage';
import DispatcherPage from './pages/DispatcherPage';
import ResponderPage from './pages/ResponderPage';
import AdminPage from './pages/AdminPage';
import ResetPasswordPage from './pages/ResetPasswordPage';

export default function App() {
  return (
    <AppProvider>
      <Shell>
        <Routes>
          <Route path="/" element={<HomePage />} />
          <Route path="/login" element={<LoginPage />} />
          <Route path="/register" element={<RegisterPage />} />
          <Route path="/report" element={<ReportPage />} />
          <Route path="/track/:token" element={<TrackingPage />} />
          <Route path="/resident" element={<ProtectedRoute roles={['resident']}><ResidentPage /></ProtectedRoute>} />
          <Route path="/dispatcher" element={<ProtectedRoute roles={['dispatcher','admin']}><DispatcherPage /></ProtectedRoute>} />
          <Route path="/responder" element={<ProtectedRoute roles={['responder']}><ResponderPage /></ProtectedRoute>} />
          <Route path="/admin" element={<ProtectedRoute roles={['admin']}><AdminPage /></ProtectedRoute>} />
          <Route path="/reset-password" element={<ResetPasswordPage />} />
          <Route path="*" element={<HomePage />} />
        </Routes>
      </Shell>
    </AppProvider>
  );
}
