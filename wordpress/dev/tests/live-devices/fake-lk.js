/* A stand-in for livekit-client in the device tests: a teacher and three students with drawn moving pictures. */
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
  function Track(kind, label, hue) {
    this.kind = kind; this.source = kind === 'video' ? 'camera' : 'microphone';
    this._s = kind === 'video' ? stream(label, hue) : null;
    this.mediaStreamTrack = this._s ? this._s.getVideoTracks()[0] : null;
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
    var t = new Track('video', 'Te', 150); this._pubs.camera = { track: t, kind: 'video' };
    var r = this.room, p = this._pubs.camera;
    setTimeout(function () { r.emit(RoomEvent.LocalTrackPublished, p); }, 30);
    return Promise.resolve();
  };
  Local.prototype.setMicrophoneEnabled = function (v) { this.isMicrophoneEnabled = v; return Promise.resolve(); };
  Local.prototype.setCameraEnabled = function (v) { this.isCameraEnabled = v; return Promise.resolve(); };
  Local.prototype.getTrackPublication = function (src) { return this._pubs[src] || null; };
  Local.prototype.publishTrack = function () { return Promise.resolve({}); };
  function Room() { Emitter.call(this); this.localParticipant = new Local(this); this.remoteParticipants = new Map(); }
  Room.prototype = Object.create(Emitter.prototype);
  Room.prototype.connect = function () {
    var self = this, list = window.__lkPeople || [['teacher-1', 'Kovács Olívia', 330, true], ['b1', 'Kiss Anna', 200, true], ['b2', 'Nagy Péter', 40, false], ['b3', 'Szabó Éva', 260, true]];
    list.forEach(function (x) { var p = new Remote(self, x[0], x[1], x[2], x[3]); self.remoteParticipants.set(p.identity, p); });
    window.__lkRoom = self;
    setTimeout(function () { self.remoteParticipants.forEach(function (p) { p.trackPublications.forEach(function (pub) { pub.setSubscribed(true); }); }); }, 60);
    return Promise.resolve();
  };
  Room.prototype.startAudio = function () { return Promise.resolve(); };
  Room.prototype.disconnect = function () { this.emit(RoomEvent.Disconnected); };
  Room.prototype.switchActiveDevice = function (k, id) { this.localParticipant.activeDeviceMap.set(k, id); return Promise.resolve(true); };
  Room.prototype.getActiveDevice = function (k) { return this.localParticipant.activeDeviceMap.get(k); };
  Room.getLocalDevices = function (kind) { return Promise.resolve(kind === 'videoinput' ? [{ deviceId: 'cam1', label: 'Camo' }, { deviceId: 'cam2', label: 'HP TrueVision HD Camera' }] : [{ deviceId: 'mic1', label: 'Rode Wireless GO' }, { deviceId: 'mic2', label: 'Beépített mikrofon' }]); };
  return { Room: Room, RoomEvent: RoomEvent, VideoPresets: { h720: { resolution: { width: 1280, height: 720 } } }, Track: { Source: { Camera: 'camera', Microphone: 'microphone', ScreenShareAudio: 'screen_share_audio' }, Kind: { Video: 'video', Audio: 'audio' } }, AudioPresets: { musicHighQualityStereo: { maxBitrate: 128000 } }, DisconnectReason: { ROOM_DELETED: 5 }, MediaDeviceFailure: { getFailure: function () { return ''; } } };
})();
