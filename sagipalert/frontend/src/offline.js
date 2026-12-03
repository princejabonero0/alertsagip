const DB = 'sagipalert-offline';

function openDb() {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open(DB, 1);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains('reports')) db.createObjectStore('reports', { keyPath: 'client_report_id' });
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

export async function queueReport(report) {
  const db = await openDb();
  await new Promise((resolve, reject) => {
    const tx = db.transaction('reports', 'readwrite');
    tx.objectStore('reports').put(report);
    tx.oncomplete = resolve;
    tx.onerror = () => reject(tx.error);
  });
}

export async function queuedCount() {
  const db = await openDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction('reports', 'readonly');
    const request = tx.objectStore('reports').count();
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

export async function submitQueued(api) {
  const db = await openDb();
  const reports = await new Promise((resolve, reject) => {
    const tx = db.transaction('reports', 'readonly');
    const request = tx.objectStore('reports').getAll();
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });

  for (const report of reports) {
    await api('/api/reports', { method: 'POST', body: report });
    await new Promise((resolve, reject) => {
      const tx = db.transaction('reports', 'readwrite');
      tx.objectStore('reports').delete(report.client_report_id);
      tx.oncomplete = resolve;
      tx.onerror = () => reject(tx.error);
    });
  }
}
