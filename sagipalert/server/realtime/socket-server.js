const express = require('express');
const http = require('http');
const crypto = require('crypto');
const cors = require('cors');
const { Server } = require('socket.io');

const app = express();
app.use(cors({ origin: (process.env.CORS_ALLOWED_ORIGINS || 'http://127.0.0.1:5173').split(','), credentials: true }));
app.use(express.json({ limit: '32kb' }));

const httpServer = http.createServer(app);
const io = new Server(httpServer, {
  cors: {
    origin: (process.env.CORS_ALLOWED_ORIGINS || 'http://127.0.0.1:5173').split(','),
    methods: ['GET', 'POST'],
  },
  transports: ['websocket', 'polling'],
});

const appKey = process.env.APP_KEY || '';
const publisherSecret = process.env.REALTIME_PUBLISH_SECRET || appKey;

function safeRoomToken(incidentId, supplied) {
  if (!appKey || !supplied) return false;
  const expected = crypto.createHmac('sha256', appKey).update(String(incidentId)).digest('hex');
  if (typeof supplied !== 'string') return false;
  return crypto.timingSafeEqual(Buffer.from(supplied), Buffer.from(expected)) && supplied.length === expected.length;
}

io.on('connection', socket => {
  socket.on('tracking:join', payload => {
    const incidentId = Number(payload?.incidentId);
    if (!Number.isInteger(incidentId) || incidentId < 1) {
      socket.emit('tracking:error', { error: 'Invalid incident' });
      return;
    }
    if (!safeRoomToken(incidentId, payload?.roomToken)) {
      socket.emit('tracking:error', { error: 'Unauthorized tracking room' });
      return;
    }
    socket.join(`incident:${incidentId}`);
    socket.emit('tracking:joined', { incidentId });
  });

  socket.on('tracking:leave', payload => {
    const incidentId = Number(payload?.incidentId);
    if (Number.isInteger(incidentId) && incidentId > 0) socket.leave(`incident:${incidentId}`);
  });
});

app.post('/publish/location', (request, response) => {
  if (!publisherSecret || request.header('x-realtime-secret') !== publisherSecret) {
    return response.status(401).json({ error: 'Unauthorized publisher' });
  }
  const incidentId = Number(request.body?.incidentId);
  if (!Number.isInteger(incidentId) || incidentId < 1) {
    return response.status(422).json({ error: 'Invalid incident' });
  }
  io.to(`incident:${incidentId}`).emit('tracking:location', request.body.location || request.body);
  return response.json({ ok: true });
});

app.post('/publish/status', (request, response) => {
  if (!publisherSecret || request.header('x-realtime-secret') !== publisherSecret) {
    return response.status(401).json({ error: 'Unauthorized publisher' });
  }
  const incidentId = Number(request.body?.incidentId);
  if (!Number.isInteger(incidentId) || incidentId < 1) {
    return response.status(422).json({ error: 'Invalid incident' });
  }
  io.to(`incident:${incidentId}`).emit('tracking:status', request.body.status || request.body);
  return response.json({ ok: true });
});

app.get('/health', (_request, response) => response.json({ ok: true, service: 'SagipAlert Realtime' }));

const port = Number(process.env.REALTIME_PORT || 9090);
httpServer.listen(port, '127.0.0.1', () => console.log(`SagipAlert realtime listening on 127.0.0.1:${port}`));
