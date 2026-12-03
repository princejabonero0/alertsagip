import { useEffect, useState } from 'react';
import { api } from '../api';

export default function AdminPage() {
  const [data, setData] = useState(null);
  const [users, setUsers] = useState([]);
  const [units, setUnits] = useState([]);
  const [retention, setRetention] = useState([]);
  const [error, setError] = useState('');

  useEffect(() => {
    api('/api/admin/dashboard').then(setData).catch(adminError => setError(adminError.message));
    api('/api/admin/users').then(result => setUsers(result.users)).catch(() => {});
    api('/api/admin/responder-units').then(result => setUnits(result.units)).catch(() => {});
    api('/api/admin/retention-settings').then(result => setRetention(result.settings)).catch(() => {});
  }, []);

  const activeUsers = users.filter(user => user.is_active).length;

  return (
    <section className="page admin-dashboard">
      <div className="dashboard-heading">
        <div>
          <p className="eyebrow">Administrator</p>
          <h1>System administration</h1>
        </div>
      </div>
      {error && <p className="error">{error}</p>}
      {data && (
        <div className="metric-grid admin-metrics">
          <article>
            <strong>{data.counts.total}</strong>
            <span>Total incidents</span>
          </article>
          <article>
            <strong>{data.counts.active}</strong>
            <span>Active incidents</span>
          </article>
          <article>
            <strong>{data.counts.critical}</strong>
            <span>Critical incidents</span>
          </article>
          <article>
            <strong>{data.response_time.avg_resolution_minutes}</strong>
            <span>Avg resolution (minutes)</span>
          </article>
        </div>
      )}

      <div className="admin-grid">
        <section>
          <div className="section-toolbar">
            <h2>Accounts</h2>
            <span>
              {activeUsers} active / {users.length} total
            </span>
          </div>
          <div className="data-list admin-account-list">
            {users.map(user => (
              <article key={user.id}>
                <div>
                  <strong>{user.full_name}</strong>
                  <span className={'badge role-' + user.role}>{user.role}</span>
                </div>
                <p>{user.email}</p>
                <span className={user.is_active ? 'success-text' : 'inactive-text'}>
                  {user.is_active ? 'Active' : 'Inactive'}
                </span>
              </article>
            ))}
          </div>
        </section>

        <section>
          <div className="section-toolbar">
            <h2>Responder units</h2>
            <span>{units.length} units</span>
          </div>
          <div className="data-list">
            {units.map(unit => (
              <article key={unit.id}>
                <div>
                  <strong>{unit.name}</strong>
                  <span className={unit.is_active ? 'success-text' : 'inactive-text'}>
                    {unit.is_active ? 'Active' : 'Inactive'}
                  </span>
                </div>
                <p>
                  {unit.agency} - {unit.barangay_name || 'No barangay assignment'}
                </p>
                <small>{unit.responder_count} responder(s)</small>
              </article>
            ))}
          </div>
          <h2>Retention settings</h2>
          <div className="data-list retention-list">
            {retention.slice(0, 8).map(setting => (
              <article key={setting.key}>
                <div>
                  <strong>{setting.key}</strong>
                  <span>{setting.value_int}</span>
                </div>
                <p>{setting.description}</p>
              </article>
            ))}
          </div>
        </section>
      </div>

      <div className="admin-actions">
        <a className="primary-button" href="/api/reports/incidents?format=csv">
          Download incident CSV
        </a>
        <a className="primary-button" href="/api/reports/incidents?format=pdf" target="_blank" rel="noreferrer">
          Download incident PDF
        </a>
      </div>
    </section>
  );
}
