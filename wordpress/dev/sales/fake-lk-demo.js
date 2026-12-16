/* Brochure copy of tests/live-devices/fake-lk.js (photos instead of drawn colours). A stand-in for livekit-client in the device tests: a teacher and three students with drawn moving pictures.
   For the failover tests (Áron, 16 December): window.__lkFail = n → the next n connections fail (the service is down);
   window.__lkDrop(reason) → the connection drops; window.__lkConnects → every connection's address and token. */
window.LivekitClient = (function () {
  function Emitter() { this.h = {}; }
  Emitter.prototype.on = function (e, f) { (this.h[e] = this.h[e] || []).push(f); return this; };
  Emitter.prototype.emit = function (e) { var a = [].slice.call(arguments, 1); (this.h[e] || []).forEach(function (f) { f.apply(null, a); }); };
  var RoomEvent = { TrackSubscribed: 'ts', TrackUnsubscribed: 'tu', TrackPublished: 'tp', ParticipantConnected: 'pc', ParticipantDisconnected: 'pd', LocalTrackPublished: 'ltp', LocalTrackUnpublished: 'ltu', TrackMuted: 'tm', TrackUnmuted: 'tum', Reconnecting: 'rc', Reconnected: 'rd', Disconnected: 'dc', ActiveSpeakersChanged: 'as', MediaDevicesChanged: 'mdc', ActiveDeviceChanged: 'adc' };
  // brochure screenshots: a photo for the named people (window.__lkImgs = { name: url }), a calm colour for the rest
  function stream(label, hue) {
    var W = 1280, H = 720, c = document.createElement('canvas'); c.width = W; c.height = H;
    var x = c.getContext('2d'), src = (window.__lkImgs || {})[label], img = null;
    // 'video:<url>#<seconds>' – a still from a real recording (the teacher's camera in the brochure)
    var vid = /^video:(.+?)(?:#([\d.]+))?$/.exec(src || '');
    if (vid) {
      img = document.createElement('video'); img.muted = true; img.playsInline = true; img.preload = 'auto';
      img.addEventListener('loadedmetadata', function () { img.currentTime = +(vid[2] || 0); });
      img.src = vid[1]; img.load();
    } else if (src && src.indexOf('figure:') !== 0) { img = new Image(); img.src = src; }
    var fig = /^figure:(\d)/.exec(src || '');
    function figure(v) { // a calm drawn silhouette on a mat at home (no real person's picture)
      var wall = ['#d9c8b4', '#c9d3c8', '#d8c4c9'][v], floor = ['#a98d72', '#8f9a8a', '#a8888f'][v], body = '#3a3330';
      x.fillStyle = wall; x.fillRect(0, 0, W, H); x.fillStyle = floor; x.fillRect(0, H * 0.68, W, H * 0.32);
      x.fillStyle = 'rgba(255,255,255,.35)'; x.fillRect(W * 0.08, H * 0.1, W * 0.2, H * 0.42); // a window
      x.fillStyle = ['#5f7d6e', '#7b5e7b', '#4d6a8a'][v]; x.beginPath(); x.moveTo(W * 0.27, H * 0.83); x.lineTo(W * 0.73, H * 0.83); x.lineTo(W * 0.68, H * 0.74); x.lineTo(W * 0.32, H * 0.74); x.closePath(); x.fill();
      x.fillStyle = body; var cx = W / 2;
      x.beginPath(); x.ellipse(cx, H * 0.77, W * 0.13, H * 0.05, 0, 0, 7); x.fill(); // legs
      x.beginPath(); x.moveTo(cx - W * 0.075, H * 0.76); x.quadraticCurveTo(cx - W * 0.08, H * 0.5, cx - W * 0.045, H * 0.45); x.lineTo(cx + W * 0.045, H * 0.45); x.quadraticCurveTo(cx + W * 0.08, H * 0.5, cx + W * 0.075, H * 0.76); x.closePath(); x.fill(); // torso
      x.beginPath(); x.arc(cx, H * 0.38, H * 0.065, 0, 7); x.fill(); // head
      x.lineWidth = H * 0.035; x.lineCap = 'round'; x.strokeStyle = body; x.beginPath();
      if (v === 1) { x.moveTo(cx - W * 0.04, H * 0.48); x.lineTo(cx - W * 0.06, H * 0.2); x.moveTo(cx + W * 0.04, H * 0.48); x.lineTo(cx + W * 0.06, H * 0.2); }
      else { x.moveTo(cx - W * 0.05, H * 0.5); x.lineTo(cx - W * 0.1, H * 0.72); x.moveTo(cx + W * 0.05, H * 0.5); x.lineTo(cx + W * 0.1, H * 0.72); }
      x.stroke();
    }
    function draw() {
      if (fig) { figure(+fig[1] % 3); return; }
      var iw = img && (img.videoWidth || img.naturalWidth), ih = img && (img.videoHeight || img.naturalHeight);
      if (img && iw && (img.complete || img.readyState >= 2)) {
        var s = Math.max(W / iw, H / ih), w = iw * s, h = ih * s;
        x.drawImage(img, (W - w) / 2, (H - h) * 0.55, w, h);
      } else { x.fillStyle = 'hsl(' + hue + ',30%,42%)'; x.fillRect(0, 0, W, H); }
    }
    draw(); setInterval(draw, 200);
    return c.captureStream ? c.captureStream(5) : null;
  }
  function tone() { // a quiet hum as the microphone (a real audio track the recording can use)
    try {
      var C = window.AudioContext || window.webkitAudioContext, c = new C(), o = c.createOscillator(), g = c.createGain(), d = c.createMediaStreamDestination();
      o.frequency.value = 220; g.gain.value = 0.05; o.connect(g); g.connect(d); o.start();
      return d.stream;
    } catch (e) { return null; }
  }
  function Track(kind, label, hue) {
    this.kind = kind; this.source = kind === 'video' ? 'camera' : 'microphone';
    this._s = kind === 'video' ? stream(label, hue) : (label === 'mic' ? tone() : null);
    this.mediaStreamTrack = this._s ? (kind === 'video' ? this._s.getVideoTracks()[0] : this._s.getAudioTracks()[0]) : null;
  }
  Track.prototype.attach = function () {
    var el = document.createElement(this.kind === 'video' ? 'video' : 'audio');
    if (this._s) { el.srcObject = this._s; el.muted = true; el.autoplay = true; el.playsInline = true; el.play && el.play().catch(function () {}); }
    return el;
  };
  Track.prototype.detach = function () { return []; };
  function Remote(room, identity, name, hue, cam) {
    this.identity = identity; this.name = name; this.isSpeaking = false; this.isCameraEnabled = cam;
    this.metadata = JSON.stringify({ role: identity.indexOf('teacher-') === 0 ? 'teacher' : 'student' });
    this.trackPublications = new Map();
    if (cam) {
      var self = this, t = new Track('video', name, hue);
      this.trackPublications.set('v', { track: t, kind: 'video', setSubscribed: function () { room.emit(RoomEvent.TrackSubscribed, t, this, self); } });
    }
  }
  function Local(room) {
    this.room = room; this.identity = window.__lkMe || 'me'; this.isMicrophoneEnabled = false; this.isCameraEnabled = false; this.activeDeviceMap = new Map([['videoinput', 'cam1'], ['audioinput', 'mic1']]); this._pubs = {};
  }
  Local.prototype.enableCameraAndMicrophone = function () {
    this.isMicrophoneEnabled = true; this.isCameraEnabled = true;
    var t = new Track('video', 'Te', 150); this._pubs.camera = { track: t, kind: 'video', source: 'camera', isMuted: false };
    this._pubs.microphone = { track: new Track('audio', 'mic'), kind: 'audio', source: 'microphone', isMuted: false };
    var r = this.room, p = this._pubs.camera, m = this._pubs.microphone;
    setTimeout(function () { r.emit(RoomEvent.LocalTrackPublished, p); r.emit(RoomEvent.LocalTrackPublished, m); }, 30);
    return Promise.resolve();
  };
  // like LiveKit: the first time on publishes a track; off mutes it (the same publication), on again unmutes it, and a
  // camera gets a new picture (LiveKit stops the camera while it is off and starts it again)
  Local.prototype._set = function (src, v) {
    var kind = src === 'camera' ? 'video' : 'audio', pub = this._pubs[src], r = this.room, self = this;
    if (src === 'camera') { this.isCameraEnabled = v; } else { this.isMicrophoneEnabled = v; }
    if (v && !pub) {
      pub = this._pubs[src] = { track: new Track(kind, kind === 'video' ? 'Te' : 'mic', 150), kind: kind, source: src, isMuted: false };
      setTimeout(function () { r.emit(RoomEvent.LocalTrackPublished, pub, self); }, 30);
    } else if (pub && pub.isMuted === v) {
      pub.isMuted = !v;
      if (v && kind === 'video') { var n = new Track('video', 'Te', 150); pub.track._s = n._s; pub.track.mediaStreamTrack = n.mediaStreamTrack; }
      setTimeout(function () { r.emit(v ? RoomEvent.TrackUnmuted : RoomEvent.TrackMuted, pub, self); }, 20);
    }
    return Promise.resolve();
  };
  Local.prototype.setMicrophoneEnabled = function (v) { return this._set('microphone', v); };
  Local.prototype.setCameraEnabled = function (v) { return this._set('camera', v); };
  Local.prototype.getTrackPublication = function (src) { return this._pubs[src] || null; };
  Local.prototype.publishTrack = function () { return Promise.resolve({}); };
  function Room() { Emitter.call(this); this.localParticipant = new Local(this); this.remoteParticipants = new Map(); }
  Room.prototype = Object.create(Emitter.prototype);
  Room.prototype.connect = function (url, token) {
    (window.__lkConnects = window.__lkConnects || []).push({ url: url, token: token });
    if (window.__lkFail > 0) { window.__lkFail--; return new Promise(function (ok, no) { setTimeout(function () { no(new Error('could not establish signal connection')); }, 150); }); }
    var self = this, list = window.__lkPeople || [['teacher-1', 'Kovács Olívia', 330, true], ['b1', 'Kiss Anna', 200, true], ['b2', 'Nagy Péter', 40, false], ['b3', 'Szabó Éva', 260, true]];
    list.forEach(function (x) { var p = new Remote(self, x[0], x[1], x[2], x[3]); self.remoteParticipants.set(p.identity, p); });
    window.__lkRoom = self;
    setTimeout(function () { self.remoteParticipants.forEach(function (p) { p.trackPublications.forEach(function (pub) { pub.setSubscribed(true); }); }); }, 60);
    return Promise.resolve();
  };
  Room.prototype.startAudio = function () { return Promise.resolve(); };
  Room.prototype.disconnect = function () { this.emit(RoomEvent.Disconnected, 1); };
  window.__lkDrop = function (reason) { if (window.__lkRoom) { window.__lkRoom.emit(RoomEvent.Disconnected, reason || 9); } };
  Room.prototype.switchActiveDevice = function (k, id) { this.localParticipant.activeDeviceMap.set(k, id); return Promise.resolve(true); };
  Room.prototype.getActiveDevice = function (k) { return this.localParticipant.activeDeviceMap.get(k); };
  Room.getLocalDevices = function (kind) { return Promise.resolve(kind === 'videoinput' ? [{ deviceId: 'cam1', label: 'Camo' }, { deviceId: 'cam2', label: 'HP TrueVision HD Camera' }] : [{ deviceId: 'mic1', label: 'Rode Wireless GO' }, { deviceId: 'mic2', label: 'Beépített mikrofon' }]); };
  return { Room: Room, RoomEvent: RoomEvent, VideoPresets: { h720: { resolution: { width: 1280, height: 720 } } }, Track: { Source: { Camera: 'camera', Microphone: 'microphone', ScreenShareAudio: 'screen_share_audio' }, Kind: { Video: 'video', Audio: 'audio' } }, AudioPresets: { musicHighQualityStereo: { maxBitrate: 128000 } }, DisconnectReason: { CLIENT_INITIATED: 1, DUPLICATE_IDENTITY: 2, PARTICIPANT_REMOVED: 4, ROOM_DELETED: 5, SIGNAL_CLOSE: 9 }, MediaDeviceFailure: { getFailure: function () { return ''; } } };
})();
