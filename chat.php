<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Booking Conversation — Lustforlife Hotel</title>
    <link rel="icon" href="/assets/favicon.ico" type="image/x-icon">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Georgia', serif;
            background: #F5F1EB;
            color: #3D3529;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        /* ── Header ── */
        .site-header {
            background: #1B3A4B;
            padding: 1.2rem 2rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .site-header .logo {
            color: #C8A96E;
            font-size: 1.1rem;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            text-decoration: none;
        }
        .site-header .tagline {
            color: rgba(255,255,255,0.5);
            font-size: 0.78rem;
            letter-spacing: 0.08em;
        }

        /* ── Loading / error states ── */
        .state-screen {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 3rem 1.5rem;
            text-align: center;
        }
        .state-screen .icon { font-size: 3rem; margin-bottom: 1rem; }
        .state-screen h2 { color: #1B3A4B; margin-bottom: 0.5rem; }
        .state-screen p { color: #7A7062; max-width: 400px; line-height: 1.6; }

        /* ── Main layout ── */
        .chat-wrapper {
            flex: 1;
            max-width: 680px;
            width: 100%;
            margin: 0 auto;
            padding: 2rem 1.5rem 4rem;
            display: flex;
            flex-direction: column;
        }

        /* ── Booking info card ── */
        .booking-card {
            background: white;
            border: 1px solid #E8E0D5;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.5rem;
        }
        .booking-card .room-name {
            font-size: 1rem;
            font-weight: bold;
            color: #1B3A4B;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .booking-card .dates {
            color: #7A7062;
            font-size: 0.88rem;
            margin-top: 0.3rem;
        }
        .booking-card .status-badge {
            display: inline-block;
            padding: 2px 10px;
            font-size: 0.75rem;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            margin-top: 0.5rem;
        }
        .booking-card .status-badge.confirmed { background: #E8F5E9; color: #2E7D32; }
        .booking-card .status-badge.blocked   { background: #FFF3E0; color: #E65100; }
        .booking-card .status-badge.cancelled { background: #FFEBEE; color: #C62828; }

        /* ── Chat thread ── */
        .chat-thread {
            display: flex;
            flex-direction: column;
            gap: 0.85rem;
            margin-bottom: 1.5rem;
        }

        .msg-bubble {
            max-width: 85%;
            padding: 0.85rem 1.1rem;
            line-height: 1.6;
            font-size: 0.95rem;
            position: relative;
        }
        .msg-bubble .msg-meta {
            font-size: 0.75rem;
            color: #999;
            margin-top: 0.4rem;
        }

        /* Hotel message (outgoing from hotel) — left aligned */
        .msg-hotel {
            background: white;
            border: 1px solid #E8E0D5;
            border-left: 3px solid #C8A96E;
            align-self: flex-start;
        }
        .msg-hotel .msg-sender {
            font-size: 0.78rem;
            color: #C8A96E;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            font-weight: bold;
            margin-bottom: 0.3rem;
        }

        /* Guest message (incoming) — right aligned */
        .msg-guest {
            background: #1B3A4B;
            color: white;
            align-self: flex-end;
        }
        .msg-guest .msg-sender {
            font-size: 0.78rem;
            color: rgba(200,169,110,0.9);
            letter-spacing: 0.06em;
            text-transform: uppercase;
            font-weight: bold;
            margin-bottom: 0.3rem;
        }
        .msg-guest .msg-meta { color: rgba(255,255,255,0.45); }

        .no-messages {
            color: #7A7062;
            font-size: 0.9rem;
            text-align: center;
            padding: 2rem;
            background: white;
            border: 1px dashed #E8E0D5;
        }

        /* ── Reply form ── */
        .reply-box {
            background: white;
            border: 1px solid #E8E0D5;
            padding: 1.25rem 1.5rem;
        }
        .reply-box h3 {
            font-size: 0.85rem;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: #1B3A4B;
            margin-bottom: 1rem;
        }
        .reply-box textarea {
            width: 100%;
            min-height: 110px;
            padding: 0.85rem;
            border: 1px solid #E8E0D5;
            background: #FAFAFA;
            color: #3D3529;
            font-family: inherit;
            font-size: 0.95rem;
            resize: vertical;
            outline: none;
            transition: border-color 0.2s;
        }
        .reply-box textarea:focus { border-color: #C8A96E; }
        .reply-box .send-btn {
            margin-top: 0.85rem;
            background: #1B3A4B;
            color: white;
            border: none;
            padding: 0.85rem 2rem;
            font-family: inherit;
            font-size: 0.85rem;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            cursor: pointer;
            transition: background 0.2s;
        }
        .reply-box .send-btn:hover { background: #243F52; }
        .reply-box .send-btn:disabled { background: #ccc; cursor: default; }

        .success-note {
            margin-top: 0.75rem;
            padding: 0.75rem 1rem;
            background: #E8F5E9;
            color: #2E7D32;
            font-size: 0.9rem;
            display: none;
        }
        .error-note {
            margin-top: 0.75rem;
            padding: 0.75rem 1rem;
            background: #FFEBEE;
            color: #C62828;
            font-size: 0.9rem;
            display: none;
        }

        /* ── Cancelled notice ── */
        .cancelled-notice {
            background: #FFEBEE;
            border: 1px solid #FFCDD2;
            color: #B71C1C;
            padding: 1rem 1.25rem;
            font-size: 0.9rem;
            text-align: center;
            margin-bottom: 1.5rem;
        }

        /* ── Footer ── */
        .site-footer {
            background: #1B3A4B;
            color: rgba(255,255,255,0.4);
            text-align: center;
            padding: 1.2rem;
            font-size: 0.78rem;
            letter-spacing: 0.06em;
        }
    </style>
</head>
<body>

<header class="site-header">
    <a href="/" class="logo">Lustforlife</a>
    <span class="tagline">Boutique Hotel · Odessa</span>
</header>

<!-- Loading state -->
<div class="state-screen" id="loadingState">
    <div class="icon">⏳</div>
    <h2>Loading your conversation…</h2>
</div>

<!-- Error state -->
<div class="state-screen" id="errorState" style="display:none;">
    <div class="icon">🔒</div>
    <h2>Link not found</h2>
    <p>This conversation link is invalid or has expired. If you need help, please contact us at <a href="mailto:admin@lustforlifeodessa.com" style="color:#1B3A4B;">admin@lustforlifeodessa.com</a></p>
</div>

<!-- Chat content -->
<div class="chat-wrapper" id="chatContent" style="display:none;">

    <div class="booking-card" id="bookingCard"></div>
    <div id="cancelledNotice" style="display:none;" class="cancelled-notice">
        This booking has been cancelled.
    </div>

    <div class="chat-thread" id="chatThread"></div>

    <div class="reply-box" id="replyBox">
        <h3>Send a message to the hotel</h3>
        <textarea id="msgBody" placeholder="Type your message here…" maxlength="3000"></textarea>
        <button class="send-btn" id="sendBtn" onclick="sendMessage()">Send Message</button>
        <div class="success-note" id="successNote">✓ Your message has been sent. We'll reply as soon as possible.</div>
        <div class="error-note" id="errorNote"></div>
    </div>

</div>

<footer class="site-footer">
    © <?= date('Y') ?> Lustforlife Hotel · Odessa, Ukraine
</footer>

<script>
    const token = new URLSearchParams(window.location.search).get('t');
    let bookingData = null;

    function escHtml(str) {
        const d = document.createElement('div');
        d.textContent = str || '';
        return d.innerHTML;
    }

    function fmtDate(iso) {
        if (!iso) return '';
        const d = new Date(iso + 'T12:00:00');
        return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
    }

    function fmtTime(iso) {
        if (!iso) return '';
        const d = new Date(iso);
        return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) +
               ' · ' + d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    }

    function renderMessages(messages, booking) {
        const thread = document.getElementById('chatThread');
        thread.innerHTML = '';

        if (!messages || messages.length === 0) {
            thread.innerHTML = '<div class="no-messages">No messages yet. Send us a message below and we\'ll reply soon.</div>';
            return;
        }

        const guestName = booking.guest_first_name + ' ' + booking.guest_last_name;

        messages.forEach(msg => {
            const isHotel = msg.direction === 'outgoing';
            const div = document.createElement('div');
            div.className = 'msg-bubble ' + (isHotel ? 'msg-hotel' : 'msg-guest');
            div.innerHTML = `
                <div class="msg-sender">${isHotel ? 'Lustforlife Hotel' : escHtml(guestName)}</div>
                <div class="msg-body">${escHtml(msg.body).replace(/\n/g, '<br>')}</div>
                <div class="msg-meta">${fmtTime(msg.sent_at)}</div>
            `;
            thread.appendChild(div);
        });

        // Auto-scroll to bottom
        thread.scrollTop = thread.scrollHeight;
    }

    function renderBookingCard(booking) {
        const statusLabels = { confirmed: 'Confirmed', blocked: 'Arriving', cancelled: 'Cancelled' };
        const roomName = booking.name_en || 'Room';
        const card = document.getElementById('bookingCard');
        card.innerHTML = `
            <div class="room-name">${escHtml(roomName)}</div>
            <div class="dates">
                Check-in: <strong>${fmtDate(booking.check_in)}</strong> &nbsp;·&nbsp;
                Check-out: <strong>${fmtDate(booking.check_out)}</strong>
            </div>
            <span class="status-badge ${booking.status}">${statusLabels[booking.status] || booking.status}</span>
        `;

        if (booking.status === 'cancelled') {
            document.getElementById('cancelledNotice').style.display = 'block';
            document.getElementById('replyBox').style.display = 'none';
        }
    }

    async function loadChat() {
        if (!token) {
            document.getElementById('loadingState').style.display = 'none';
            document.getElementById('errorState').style.display = 'flex';
            return;
        }

        try {
            const res = await fetch('/api/chat.php?action=messages&token=' + encodeURIComponent(token));
            const data = await res.json();

            document.getElementById('loadingState').style.display = 'none';

            if (!res.ok || data.error) {
                document.getElementById('errorState').style.display = 'flex';
                return;
            }

            bookingData = data.booking;
            renderBookingCard(bookingData);
            renderMessages(data.messages, bookingData);

            document.getElementById('chatContent').style.display = 'flex';

        } catch (e) {
            document.getElementById('loadingState').style.display = 'none';
            document.getElementById('errorState').style.display = 'flex';
        }
    }

    async function sendMessage() {
        const body = document.getElementById('msgBody').value.trim();
        if (!body) return;

        const btn = document.getElementById('sendBtn');
        const successNote = document.getElementById('successNote');
        const errorNote = document.getElementById('errorNote');

        btn.disabled = true;
        btn.textContent = 'Sending…';
        successNote.style.display = 'none';
        errorNote.style.display = 'none';

        try {
            const res = await fetch('/api/chat.php?action=send', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ token, body })
            });
            const data = await res.json();

            if (data.success) {
                document.getElementById('msgBody').value = '';
                successNote.style.display = 'block';
                // Reload messages to show the sent one
                await loadChatMessages();
            } else {
                errorNote.textContent = data.error || 'Could not send message. Please try again.';
                errorNote.style.display = 'block';
            }
        } catch (e) {
            errorNote.textContent = 'Network error. Please check your connection and try again.';
            errorNote.style.display = 'block';
        }

        btn.disabled = false;
        btn.textContent = 'Send Message';
    }

    async function loadChatMessages() {
        if (!token) return;
        try {
            const res = await fetch('/api/chat.php?action=messages&token=' + encodeURIComponent(token));
            const data = await res.json();
            if (data.messages && bookingData) {
                renderMessages(data.messages, bookingData);
            }
        } catch (e) {}
    }

    // Allow Ctrl+Enter to send
    document.addEventListener('DOMContentLoaded', () => {
        document.getElementById('msgBody').addEventListener('keydown', function(e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') sendMessage();
        });
        loadChat();
    });
</script>

</body>
</html>
