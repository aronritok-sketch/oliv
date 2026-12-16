/* A stand-in for livekit-client in the device tests: a teacher and three students with drawn moving pictures.
   For the failover tests (Áron, 16 December): window.__lkFail = n → the next n connections fail (the service is down);
   window.__lkDrop(reason) → the connection drops; window.__lkConnects → every connection's address and token. */
window.LivekitClient = (function () {
  function Emitter() { this.h = {}; }
  Emitter.prototype.on = function (e, f) { (this.h[e] = this.h[e] || []).push(f); return this; };
  Emitter.prototype.emit = function (e) { var a = [].slice.call(arguments, 1); (this.h[e] || []).forEach(function (f) { f.apply(null, a); }); };
  var RoomEvent = { TrackSubscribed: 'ts', TrackUnsubscribed: 'tu', TrackPublished: 'tp', ParticipantConnected: 'pc', ParticipantDisconnected: 'pd', LocalTrackPublished: 'ltp', LocalTrackUnpublished: 'ltu', TrackMuted: 'tm', TrackUnmuted: 'tum', Reconnecting: 'rc', Reconnected: 'rd', Disconnected: 'dc', ActiveSpeakersChanged: 'as', MediaDevicesChanged: 'mdc', ActiveDeviceChanged: 'adc' };
  function stream(label, hue) {
    var c = document.createElement('canvas'); c.width = 640; c.height = 360;
    var x = c.getContext('2d'), n = 0;
    setInterval(function () { n++; x.fillStyle = 'hsl(' + hue + ',45%,' + (30 + (n % 20)) + '%)'; x.fillRect(0, 0, 640, 360); x.fillStyle = '#fff'; x.font = 'bold 40px sans-serif'; x.fillText(label, 30, 190); }, 200);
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
    this.room = room; this.identity = 'me'; this.isMicrophoneEnabled = false; this.isCameraEnabled = false; this.activeDeviceMap = new Map([['videoinput', 'cam1'], ['audioinput', 'mic1']]); this._pubs = {};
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
