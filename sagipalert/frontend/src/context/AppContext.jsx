import { createContext, useContext, useEffect, useState } from 'react';
import { api } from '../api';

const AppContext = createContext(null);

export function AppProvider({ children }) {
  const [user, setUser] = useState(null);
  const [language, setLanguage] = useState(() => localStorage.getItem('sagip_language') || 'en');

  useEffect(() => {
    localStorage.setItem('sagip_language', language);
  }, [language]);

  useEffect(() => {
    api('/api/auth/me').then(data => setUser(data.user)).catch(() => setUser(null));
  }, []);

  return <AppContext.Provider value={{ user, setUser, language, setLanguage }}>{children}</AppContext.Provider>;
}

export function useApp() {
  return useContext(AppContext);
}
