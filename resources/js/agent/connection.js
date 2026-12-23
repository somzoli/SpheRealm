/** Requests to the agent of a computer through the gateway. */
export class Connection {
    #socket = null;
    #next = 1;
    #waiting = new Map();

    /** @param events { opened(notice), notice(notice), closed(reason, code), picture(ArrayBuffer) } */
    constructor(events) {
        this.events = events;
    }

    open(url) {
        this.#socket = new WebSocket(url);
        this.#socket.binaryType = 'arraybuffer';
        this.#socket.onmessage = ({ data }) => (typeof data === 'string' ? this.#receive(JSON.parse(data)) : this.events.picture(data));
        this.#socket.onclose = ({ reason, code }) => {
            this.#waiting.forEach(({ reject }) => reject(new Error('The connection was lost.')));
            this.#waiting.clear();
            this.events.closed(reason, code);
        };
    }

    close() {
        if (!this.#socket) return;
        this.#socket.onclose = null;
        this.#socket.close();
    }

    /** Keyboard and mouse. There is no answer. */
    input(events) {
        if (this.#socket?.readyState === WebSocket.OPEN) this.#socket.send(JSON.stringify({ input: events }));
    }

    call(op, args = {}) {
        return new Promise((resolve, reject) => {
            if (this.#socket?.readyState !== WebSocket.OPEN) {
                reject(new Error('The computer is not connected.'));
                return;
            }
            const id = this.#next++;
            this.#waiting.set(id, { resolve, reject });
            this.#socket.send(JSON.stringify({ id, op, args }));
        });
    }

    #receive(message) {
        if (message.event === 'opened') {
            this.events.opened(message.notice);
            return;
        }
        if (message.event === 'notice') {
            this.events.notice(message.notice);
            return;
        }
        const waiting = this.#waiting.get(message.id);
        this.#waiting.delete(message.id);
        message.ok ? waiting?.resolve(message.data) : waiting?.reject(new Error(message.error));
    }
}
