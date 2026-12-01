import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/**
 * Push replacement for a LiveComponent `data-poll`: subscribes to a Mercure topic (the hub is
 * embedded in the Swoole server, see swoole_bundle_mercure.yaml) and runs a LiveAction of the
 * enclosing component whenever an update arrives.
 *
 * Place it on an element inside the component; it closes the stream when that element leaves the
 * DOM (e.g. the component stops awaiting a payment). EventSource reconnects on its own; after a
 * reconnect the action runs once, in case an update was missed while disconnected.
 */
export default class extends Controller {
    static values = {
        url: String,
        action: String,
    };

    async connect() {
        const root = this.element.closest('[data-controller~="live"]');
        if (!root) {
            return;
        }

        this.component = await getComponent(root);
        this.open();
    }

    disconnect() {
        this.close();
    }

    urlValueChanged() {
        if (this.source) {
            this.close();
            this.open();
        }
    }

    open() {
        if (!this.urlValue || !this.component || this.source) {
            return;
        }

        let opened = false;
        this.source = new EventSource(this.urlValue);
        this.source.addEventListener('open', () => {
            if (opened) {
                this.run();
            }
            opened = true;
        });
        this.source.addEventListener('message', () => this.run());
    }

    close() {
        this.source?.close();
        this.source = null;
    }

    run() {
        this.component?.action(this.actionValue);
    }
}
