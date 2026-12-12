// Live chat over a WebSocket. Without this script, /chat is a plain form
// and a list that updates when the page is reloaded.
'use strict';

(() => {
    const room = document.querySelector('#chat');
    if (!room || !('WebSocket' in window)) {
        return;
    }

    const log = room.querySelector('[data-chat-log]');
    const status = room.querySelector('[data-chat-status]');
    const presence = room.querySelector('[data-chat-presence]');
    const form = room.querySelector('[data-chat-form]');
    const textarea = form.querySelector('textarea');
    const socketUrl = room.dataset.socketUrl;
    const baseTitle = document.title;

    let ticket = room.dataset.ticket;   // good for one connection, within a minute
    let lastId = Number(room.dataset.lastId) || 0;
    let me = null;
    let socket = null;
    let ready = false;
    let retryDelay = 1000;
    let retryTimer = null;
    let unseen = 0;

    const setStatus = (text, state) => {
        status.textContent = text;
        status.dataset.state = state;
    };

    const nearBottom = () => log.scrollHeight - log.scrollTop - log.clientHeight < 80;
    const scrollToBottom = () => {
        log.scrollTop = log.scrollHeight;
    };

    function render(message) {
        const item = document.createElement('li');
        item.className = 'chat-message';
        item.dataset.id = message.id;
        if (me && message.author.username === me.username) {
            item.classList.add('mine');
        }

        const author = document.createElement('a');
        author.className = 'chat-author';
        author.href = `/author/${encodeURIComponent(message.author.username)}`;
        author.textContent = message.author.displayName;

        const time = document.createElement('time');
        time.className = 'muted';
        time.dateTime = message.iso;
        time.textContent = message.time;

        const body = document.createElement('div');
        body.className = 'chat-body';
        body.innerHTML = message.html;  // built and escaped by the server's PostFormatter

        item.append(author, ' ', time, body);

        return item;
    }

    function append(messages) {
        const fresh = messages.filter((message) => message.id > lastId);
        if (fresh.length === 0) {
            return;
        }
        const stick = nearBottom();
        room.querySelector('[data-chat-empty]')?.remove();
        for (const message of fresh) {
            log.append(render(message));
            lastId = message.id;
            if (document.hidden && message.author.username !== me?.username) {
                unseen++;
            }
        }
        document.title = unseen > 0 ? `(${unseen}) ${baseTitle}` : baseTitle;
        if (stick) {
            scrollToBottom();
        }
    }

    function showPresence(people) {
        const names = people.map((person) => person.displayName);
        presence.hidden = names.length === 0;
        presence.textContent = names.length === 1 ? `Here now: just ${names[0]}` : `Here now: ${names.join(', ')}`;
    }

    function showError(text) {
        let error = form.querySelector('.chat-error');
        if (!error) {
            error = document.createElement('p');
            error.className = 'chat-error';
            error.setAttribute('role', 'alert');
            form.prepend(error);
        }
        error.textContent = text;
    }

    function clearError() {
        form.querySelector('.chat-error')?.remove();
        form.querySelector('.errors')?.remove();
    }

    function connect() {
        clearTimeout(retryTimer);
        retryTimer = null;
        if (socket) {
            return;
        }
        setStatus('Connecting…', 'connecting');

        const usedTicket = ticket;
        ticket = null;
        socket = new WebSocket(socketUrl);

        socket.addEventListener('open', () => {
            socket.send(JSON.stringify({ type: 'auth', ticket: usedTicket, after: lastId }));
        });

        socket.addEventListener('message', (event) => {
            const data = JSON.parse(event.data);
            switch (data.type) {
                case 'ready':
                    ready = true;
                    retryDelay = 1000;
                    me = data.you;
                    setStatus('Live', 'live');
                    append(data.messages);
                    showPresence(data.presence);
                    break;
                case 'message':
                    append([data.message]);
                    break;
                case 'presence':
                    showPresence(data.presence);
                    break;
                case 'error':
                    showError(data.error);
                    break;
            }
        });

        socket.addEventListener('close', () => {
            socket = null;
            ready = false;
            presence.hidden = true;
            setStatus('Disconnected. Reconnecting…', 'offline');
            retryTimer = setTimeout(reconnect, retryDelay);
            retryDelay = Math.min(retryDelay * 2, 30000);
        });
    }

    // Each connection needs a fresh ticket; getting one also tells us if we're still logged in.
    async function reconnect() {
        retryTimer = null;
        try {
            const response = await fetch('/chat/ticket', { credentials: 'same-origin', cache: 'no-store' });
            if (response.status === 401) {
                setStatus('You have been logged out. Log in again to chat.', 'offline');
                return;
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            ticket = (await response.json()).ticket;
            connect();
        } catch {
            retryTimer = setTimeout(reconnect, retryDelay);
            retryDelay = Math.min(retryDelay * 2, 30000);
        }
    }

    form.addEventListener('submit', (event) => {
        if (!ready) {
            return;  // not live: let the form post the old-fashioned way
        }
        event.preventDefault();
        const text = textarea.value;
        if (text.trim() === '') {
            return;
        }
        clearError();
        socket.send(JSON.stringify({ type: 'say', text }));
        textarea.value = '';
        scrollToBottom();
    });

    // Enter sends; Shift+Enter (or Enter while composing with an IME) adds a line.
    textarea.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            form.requestSubmit();
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            unseen = 0;
            document.title = baseTitle;
            // Phones suspend background tabs; come back quickly instead of waiting out the backoff.
            if (!socket && retryTimer) {
                retryDelay = 1000;
                clearTimeout(retryTimer);
                reconnect();
            }
        }
    });

    scrollToBottom();
    connect();
})();
