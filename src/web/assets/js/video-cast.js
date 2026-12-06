/**
 * Cast a lesson video to a TV: Chromecast through the Cast sender SDK, or
 * AirPlay through the Remote Playback API (Safari).
 *
 * Author: Tim Rice
 *
 * The TV has no session cookie, so it is given signed links from
 * /media-cast-link.php. Markup: includes/partials/media-embed.php.
 */
(function () {
    'use strict';

    var LINK_URL = '/media-cast-link.php';
    var SDK_URL = 'https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1';
    var SDK_WAIT_MS = 5000;
    // Mint a new link rather than cast one with less than this left on it.
    var MIN_LIFE_MS = 30 * 60 * 1000;
    // Some browsers accept a picker request and then never open one.
    var PICKER_WAIT_MS = 6000;
    var CAPTION_TRACK_ID = 1;

    var videos = document.querySelectorAll('video[data-cast-id]');
    if (!videos.length) { return; }

    loadCastSdk(function (sdkReady) {
        for (var i = 0; i < videos.length; i++) {
            setup(videos[i], sdkReady);
        }
    });

    // ------------------------------------------------------------ SDK loader
    // Chromium only. A browser whose loader never answers counts as unable
    // after SDK_WAIT_MS.
    function loadCastSdk(done) {
        var finished = false;
        function finish(ok) {
            if (finished) { return; }
            finished = true;
            done(!!(ok && window.cast && window.cast.framework && window.chrome && window.chrome.cast));
        }
        if (!window.chrome || typeof window.fetch !== 'function') { finish(false); return; }
        window.__onGCastApiAvailable = function (isAvailable) {
            if (isAvailable) {
                try {
                    cast.framework.CastContext.getInstance().setOptions({
                        receiverApplicationId: chrome.cast.media.DEFAULT_MEDIA_RECEIVER_APP_ID,
                        autoJoinPolicy: chrome.cast.AutoJoinPolicy.ORIGIN_SCOPED
                    });
                } catch (e) {
                    isAvailable = false;
                }
            }
            finish(isAvailable);
        };
        var s = document.createElement('script');
        s.src = SDK_URL;
        s.async = true;
        s.onerror = function () { finish(false); };
        document.head.appendChild(s);
        setTimeout(function () { finish(false); }, SDK_WAIT_MS);
    }

    // ------------------------------------------------------------ per video
    function setup(video, sdkReady) {
        var wrap   = video.closest('.video-cast');
        var bar    = wrap && wrap.querySelector('.video-cast-bar');
        var button = wrap && wrap.querySelector('[data-cast-button]');
        var status = wrap && wrap.querySelector('[data-cast-status]');
        if (!bar || !button) { return; }

        var link = null;       // {url, expires, captions?} for this video and learner
        var minting = null;    // the fetch in flight, shared by every caller

        function say(text) { if (status) { status.textContent = text || ''; } }

        function setState(text, casting) {
            say(text);
            button.setAttribute('aria-pressed', casting ? 'true' : 'false');
            button.innerHTML = casting
                ? '<i class="bi bi-cast"></i> Stop casting'
                : '<i class="bi bi-cast"></i> Cast to TV';
        }

        function linkIsFresh() {
            return link !== null && link.expires * 1000 - Date.now() > MIN_LIFE_MS;
        }

        function mint() {
            if (minting) { return minting; }
            var body = new FormData();
            body.append('csrf_token', button.getAttribute('data-csrf') || '');
            body.append('c', video.getAttribute('data-cast-id'));
            var cap = video.getAttribute('data-cast-captions');
            var track = video.querySelector('track');
            if (cap) {
                body.append('t', cap);
                body.append('tl', (track && track.getAttribute('srclang')) || 'en');
            }
            minting = fetch(LINK_URL, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) {
                    // The token may have moved on; keep the current one for next time.
                    var t = r.headers.get('X-CSRF-Token');
                    if (t) { button.setAttribute('data-csrf', t); }
                    if (!r.ok) { throw new Error('link ' + r.status); }
                    return r.json();
                })
                .then(function (j) {
                    if (!j || typeof j.url !== 'string' || typeof j.expires !== 'number') {
                        throw new Error('bad link');
                    }
                    link = j;
                    return j;
                })
                .finally(function () { minting = null; });
            return minting;
        }

        function freshLink() {
            return linkIsFresh() ? Promise.resolve(link) : mint();
        }

        if (sdkReady) {
            setupChromecast(video, bar, button, say, setState, freshLink);
        } else {
            setupRemotePlayback(video, bar, button, say, setState, freshLink,
                function () { return link; }, function () { link = null; });
        }
    }

    // ------------------------------------------------- Chromecast (Cast SDK)
    // One cast session per page; castingVideo is the video on the TV now.
    var castingVideo = null;
    var remote = null;         // {player, controller}, created on first use

    function remoteState() {
        if (!remote) {
            var player = new cast.framework.RemotePlayer();
            remote = { player: player, controller: new cast.framework.RemotePlayerController(player) };
        }
        return remote;
    }

    function captionsShowing(video) {
        var tracks = video.textTracks || [];
        for (var i = 0; i < tracks.length; i++) {
            if ((tracks[i].kind === 'captions' || tracks[i].kind === 'subtitles') && tracks[i].mode === 'showing') {
                return true;
            }
        }
        return false;
    }

    function setupChromecast(video, bar, button, say, setState, freshLink) {
        var ctx = cast.framework.CastContext.getInstance();
        var States = cast.framework.CastState;
        var rs = remoteState();
        var lastTime = 0;
        var duration = 0;

        // Turn off Chrome's own cast icon on Android: it sends the session URL,
        // which a TV cannot open, and no captions.
        video.disableRemotePlayback = true;

        function showFor(state) {
            bar.hidden = state === States.NO_DEVICES_AVAILABLE;
            // Have the link ready, so pressing Cast goes straight to the TV.
            if (!bar.hidden) { freshLink().catch(function () { /* retried on click */ }); }
        }
        showFor(ctx.getCastState());
        ctx.addEventListener(cast.framework.CastContextEventType.CAST_STATE_CHANGED, function (e) {
            showFor(e.castState);
        });

        function loadOnTv(l) {
            var session = ctx.getCurrentSession();
            if (!session) { throw { code: 'session_error' }; }
            var source = video.querySelector('source');
            var mime = (source && source.getAttribute('type')) || 'video/mp4';

            var info = new chrome.cast.media.MediaInfo(l.url, mime);
            info.streamType = chrome.cast.media.StreamType.BUFFERED;
            info.metadata = new chrome.cast.media.GenericMediaMetadata();
            info.metadata.title = document.title;

            var track = video.querySelector('track');
            if (l.captions && track) {
                var t = new chrome.cast.media.Track(CAPTION_TRACK_ID, chrome.cast.media.TrackType.TEXT);
                t.trackContentId = l.captions;
                t.trackContentType = 'text/vtt';
                t.subtype = chrome.cast.media.TextTrackType.CAPTIONS;
                t.name = track.getAttribute('label') || 'Captions';
                t.language = track.getAttribute('srclang') || 'en';
                info.tracks = [t];
                info.textTrackStyle = new chrome.cast.media.TextTrackStyle();
            }
            var request = new chrome.cast.media.LoadRequest(info);
            request.autoplay = true;
            request.currentTime = video.currentTime || 0;
            request.activeTrackIds = (info.tracks && captionsShowing(video)) ? [CAPTION_TRACK_ID] : [];

            return session.loadMedia(request).then(function (err) {
                if (err) { throw { code: err }; }
                video.pause();
                castingVideo = video;
                lastTime = request.currentTime;
                var device = session.getCastDevice();
                setState('Playing on ' + ((device && device.friendlyName) || 'the TV') + '.', true);
            });
        }

        button.addEventListener('click', function () {
            if (castingVideo === video) {
                ctx.endCurrentSession(true);
                return;
            }
            say('');
            // The picker has to open straight from the click; the link can
            // follow once a TV is chosen.
            var ask = ctx.getCurrentSession() ? Promise.resolve() : ctx.requestSession();
            button.disabled = true;
            ask.then(function () {
                say('Sending the video to the TV...');
                return freshLink();
            })
                .then(loadOnTv)
                .catch(function (err) {
                    var code = err && (err.code || err);
                    if (code === 'cancel') {
                        say('');
                    } else if (code === 'receiver_unavailable') {
                        say('No TV was found on this network.');
                    } else {
                        say('The video could not be sent to the TV. Reload the page and try again.');
                    }
                })
                .finally(function () { button.disabled = false; });
        });

        // Caption changes on the page are passed on to the TV.
        if (video.textTracks && video.textTracks.addEventListener) {
            video.textTracks.addEventListener('change', function () {
                if (castingVideo !== video) { return; }
                var session = ctx.getCurrentSession();
                var media = session && session.getMediaSession();
                if (!media || !media.media || !media.media.tracks) { return; }
                var ids = captionsShowing(video) ? [CAPTION_TRACK_ID] : [];
                media.editTracksInfo(new chrome.cast.media.EditTracksInfoRequest(ids),
                    function () {}, function () {});
            });
        }

        var Ev = cast.framework.RemotePlayerEventType;
        rs.controller.addEventListener(Ev.CURRENT_TIME_CHANGED, function () {
            if (castingVideo === video && rs.player.currentTime > 0) { lastTime = rs.player.currentTime; }
        });
        rs.controller.addEventListener(Ev.DURATION_CHANGED, function () {
            if (castingVideo === video && rs.player.duration > 0) { duration = rs.player.duration; }
        });
        // Pass 'ended' to the page, so finishing on the TV completes the lesson.
        rs.controller.addEventListener(Ev.PLAYER_STATE_CHANGED, function () {
            if (castingVideo === video && rs.player.playerState === chrome.cast.media.PlayerState.IDLE
                && duration > 0 && lastTime >= duration - 2) {
                video.dispatchEvent(new Event('ended'));
            }
        });
        // Back on the page, the video picks up where the TV left it.
        rs.controller.addEventListener(Ev.IS_CONNECTED_CHANGED, function () {
            if (rs.player.isConnected || castingVideo !== video) { return; }
            castingVideo = null;
            if (lastTime > 0) {
                try { video.currentTime = lastTime; } catch (e) { /* not seekable yet */ }
            }
            setState('', false);
        });
    }

    // ------------------------------------- AirPlay (Remote Playback API)
    function setupRemotePlayback(video, bar, button, say, setState, freshLink, currentLink, dropLink) {
        var rp = video.remote;
        var hasRemote = !!(rp && typeof rp.prompt === 'function');
        var hasAirPlay = typeof video.webkitShowPlaybackTargetPicker === 'function';
        if (!hasRemote && !hasAirPlay) { return; }
        var retried = false;
        var canHls = !!video.canPlayType('application/vnd.apple.mpegurl');
        var captionsOn = captionsShowing(video);

        // The HLS playlist where the browser plays HLS (only that carries
        // captions to an Apple TV), the plain video otherwise.
        function target(l) {
            return (l.hls && canHls) ? l.hls : l.url;
        }

        function hasCaptionsOnTv() {
            var l = currentLink();
            return !!(l && l.hls && canHls && video.currentSrc === l.hls);
        }

        function castingText() {
            return hasCaptionsOnTv() ? 'Playing on the TV.' : 'Playing on the TV. Captions show on this screen only.';
        }

        // The playlist has its own caption track, which replaces the page's
        // <track> and takes over the state the learner had chosen.
        video.textTracks.addEventListener('change', function () { captionsOn = captionsShowing(video); });
        video.textTracks.addEventListener('addtrack', function (e) {
            var t = e.track;
            if (t && (t.kind === 'captions' || t.kind === 'subtitles')) {
                t.mode = captionsOn ? 'showing' : 'hidden';
            }
        });

        // Keeps the place and play state. src takes priority over <source>.
        function useLink(l) {
            if (!l) { return; }
            var src = target(l);
            if (video.currentSrc === src) { return; }
            if (src === l.hls) {
                captionsOn = captionsShowing(video);
                var tracks = video.querySelectorAll('track');
                for (var i = 0; i < tracks.length; i++) { tracks[i].remove(); }
            }
            var at = video.currentTime || 0;
            var wasPlaying = !video.paused && !video.ended;
            video.addEventListener('loadedmetadata', function restore() {
                video.removeEventListener('loadedmetadata', restore);
                if (at > 0) { try { video.currentTime = at; } catch (e) { /* not seekable yet */ } }
                if (wasPlaying) { video.play().catch(function () { /* autoplay refused */ }); }
            });
            video.src = src;
        }

        function prepare() {
            return freshLink().then(function (l) { useLink(l); return l; });
        }

        function isReady() {
            var l = currentLink();
            return l !== null && l.expires * 1000 - Date.now() > MIN_LIFE_MS && video.currentSrc === target(l);
        }

        function openPicker() {
            if (hasRemote) {
                var settled = false;
                var timer = setTimeout(function () {
                    if (!settled && rp.state === 'disconnected') {
                        say('If no list of TVs appeared, this browser cannot cast. Casting works in Chrome and in Safari on iPhone, iPad and Mac. In other browsers, use the browser menu to cast the tab.');
                    }
                }, PICKER_WAIT_MS);
                return rp.prompt().finally(function () {
                    settled = true;
                    clearTimeout(timer);
                });
            }
            video.webkitShowPlaybackTargetPicker();
            return Promise.resolve();
        }

        // Only offer casting once there is somewhere to cast to.
        if (hasRemote) {
            rp.watchAvailability(function (available) {
                bar.hidden = !available;
                if (available) { prepare().catch(function () { /* retried on click */ }); }
            }).catch(function () {
                // Cannot look for a TV at all (Edge on Android): no button.
            });

            rp.addEventListener('connecting', function () { setState('Connecting to the TV...', true); });
            rp.addEventListener('connect', function () { setState(castingText(), true); });
            rp.addEventListener('disconnect', function () { setState('', false); });
        } else {
            video.addEventListener('webkitplaybacktargetavailabilitychanged', function (ev) {
                bar.hidden = ev.availability !== 'available';
                if (ev.availability === 'available') { prepare().catch(function () {}); }
            });
            video.addEventListener('webkitcurrentplaybacktargetiswirelesschanged', function () {
                var on = !!video.webkitCurrentPlaybackTargetIsWireless;
                setState(on ? castingText() : '', on);
            });
        }

        button.addEventListener('click', function () {
            say('');
            if (isReady()) {
                openPicker().catch(explain);
                return;
            }
            // Link not ready yet; most browsers still open the picker shortly
            // after a click.
            button.disabled = true;
            say('Getting the video ready for the TV...');
            prepare()
                .then(function () { say(''); return openPicker(); })
                .catch(explain)
                .finally(function () { button.disabled = false; });
        });

        function explain(err) {
            var name = err && err.name;
            if (name === 'NotAllowedError') {
                say('Press Cast again to choose a TV.');
            } else if (name === 'NotFoundError') {
                say('No TV was found on this network.');
            } else if (name === 'AbortError') {
                say('');
            } else if (name === 'NotSupportedError') {
                say('This browser cannot cast this video. Try your browser menu: Cast, then Cast tab.');
            } else {
                say('The video could not be sent to the TV. Reload the page and try again.');
            }
        }

        // A lapsed link fails like a network error: fetch a new one, once.
        video.addEventListener('error', function () {
            var l = currentLink();
            if (!l || retried || video.currentSrc !== target(l)) { return; }
            retried = true;
            dropLink();
            prepare().catch(function () {
                say('The video stopped loading. Reload the page to keep watching.');
            });
        });
        video.addEventListener('playing', function () { retried = false; });
    }
})();
