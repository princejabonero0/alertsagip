import { useEffect, useState } from 'react';
import { api } from '../api';

export default function ResidentPage() {
  const [incidents, setIncidents] = useState([]);
  const [notifications, setNotifications] = useState([]);
  const [filter, setFilter] = useState('all');

  useEffect(() => {
    api('/api/resident/incidents').then(data => setIncidents(data.incidents)).catch(() => {});
    api('/api/notifications').then(data => setNotifications(data.notifications)).catch(() => {});
  }, []);

  const visible = filter === 'all'
    ? incidents
    : incidents.filter(incident => incident.status === filter);

  const activeCount = incidents.filter(incident => !['resolved', 'closed', 'rejected'].includes(incident.status)).length;

  return (
    <section className="page resident-dashboard">
      <div className="dashboard-heading">
        <div><p className="eyebrow">Resident</p><h1>My emergency reports</h1></div>
        <a className="primary-button" href="/report">Report emergency</a>
      </div>

      <div className="metric-grid resident-metrics">
        <article><strong>{incidents.length}</strong><span>Reports submitted</span></article>
        <article><strong>{activeCount}</strong><span>Active reports</span></article>
        <article><strong>{notifications.filter(item => !item.read_at).length}</strong><span>Unread notifications</span></article>
      </div>

      <div className="resident-grid">
        <section>
          <div className="section-toolbar">
            <h2>Report history</h2>
            <select value={filter} onChange={event => setFilter(event.target.value)} aria-label="Filter reports">
              <option value="all">All statuses</option>
              <option value="reported">Reported</option>
              <option value="verified">Verified</option>
              <option value="dispatched">Dispatched</option>
              <option value="accepted">Accepted</option>
              <option value="en_route">En route</option>
              <option value="on_scene">On scene</option>
              <option value="resolved">Resolved</option>
              <option value="closed">Closed</option>
              <option value="rejected">Rejected</option>
            </select>
          </div>
          <div className="data-list">
            {visible.map(incident => (
              <article key={incident.id} className="resident-report-card">
                <div><strong>{incident.code}</strong><span className={'badge status-' + incident.status}>{incident.status}</span></div>
                <p>{incident.type} - {incident.address_text || 'Location recorded'}</p>
                <small>{incident.created_at}</small>
              </article>
            ))}
            {!visible.length && <p className="empty-state">No reports match this filter.</p>}
          </div>
        </section>

        <aside className="notifications-panel">
          <h2>Notifications</h2>
          {notifications.map(notification => (
            <article key={notification.id} className={notification.read_at ? 'notification read' : 'notification unread'}>
              <strong>{notification.title}</strong>
              <p>{notification.body}</p>
              <small>{notification.created_at}</small>
            </article>
          ))}
          {!notifications.length && <p className="empty-state">No notifications yet.</p>}
        </aside>
      </div>
    </section>
  );
}
