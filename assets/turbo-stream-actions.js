import { StreamActions } from "@hotwired/turbo"
import { afterWindow, leaveTogether } from "./after_window.js"
import { answeredHere, holdsPlace } from "./answered_here.js"
import { setData } from "./row_data.js"
import { putBack, takeOff } from "./taken_off.js"

// Custom Turbo Stream action to add a CSS class to an element
// Usage: <turbo-stream action="add_class" target="element-id" class-name="my-class"></turbo-stream>
StreamActions.add_class = function() {
    const targetId = this.getAttribute("target")
    const className = this.getAttribute("class-name")
    const element = document.getElementById(targetId)
    if (element && className) {
        element.classList.add(className)
    }
}

// Custom Turbo Stream action to remove a CSS class from an element
// Usage: <turbo-stream action="remove_class" target="element-id" class-name="my-class"></turbo-stream>
StreamActions.remove_class = function() {
    const targetId = this.getAttribute("target")
    const className = this.getAttribute("class-name")
    const element = document.getElementById(targetId)
    if (element && className) {
        element.classList.remove(className)
    }
}

// What the search and the filters of a page read of a row (its data attributes), when only a part of the row is drawn anew. A row
// that does not say it to this person does not begin to. far_rows.js reads the same stream for rows that are not in the page.
// Usage: <turbo-stream action="set_data" target="library-collection-…" values='{"comment":"…"}'></turbo-stream>
StreamActions.set_data = function() {
    setData(document.getElementById(this.getAttribute("target")), JSON.parse(this.getAttribute("values")))
}

// Custom Turbo Stream action to go to another page of ours after a modal form saved (the modal closes first: a
// redirect answering a form inside `modal-frame` would only empty the frame). Only a path of this site is followed.
// `replace`: in the place of this page, which is no more - Back does not lead to it.
// Usage: <turbo-stream action="visit" url="/en/my-galleries/…" [replace]></turbo-stream>
StreamActions.visit = function() {
    const url = this.getAttribute("url") || ""
    if (url.startsWith("/") && !url.startsWith("//") && window.Turbo) {
        window.Turbo.visit(url, { action: this.hasAttribute("replace") ? "replace" : "advance" })
    }
}

// A card leaves its list at one tap and comes back with Undo (taken_off.js). `empties`: it was the last one, the template
// is what the list says then.
// Usage: <turbo-stream action="take_off" target="library-wishlist-…" [empties="wishlist-list-container"]>[<template>…</template>]</turbo-stream>
StreamActions.take_off = function() {
    const empties = this.getAttribute("empties")
    takeOff(this.getAttribute("target"), { empties, emptyState: empties === null ? null : this.templateContent })
}

// A button was answered where it stands: its box keeps its place and gets the focus back. The first and the last stream of the answer
// Usage: <turbo-stream action="holds_place" target="request-votes-…"></turbo-stream>…<turbo-stream action="answered_here" target="request-votes-…"></turbo-stream>
StreamActions.holds_place = function() {
    holdsPlace(document.getElementById(this.getAttribute("target")))
}

StreamActions.answered_here = function() {
    answeredHere(document.getElementById(this.getAttribute("target")))
}

// A Live component of the page draws itself again: the server changed what it shows (Undo in the comparison). Its choices stay.
// Usage: <turbo-stream action="render_again" component="Comparison"></turbo-stream>
StreamActions.render_again = function() {
    const root = document.querySelector(`[data-live-name-value="${CSS.escape(this.getAttribute("component"))}"]`)
    if (root !== null) {
        import("@symfony/ux-live-component").then(({ getComponent }) => getComponent(root)).then((component) => component.render())
    }
}

// The streams in its template, once the window has gone (after_window.js)
// Usage: <turbo-stream action="after_window"><template><turbo-stream …></turbo-stream>…</template></turbo-stream>
StreamActions.after_window = function() {
    const streams = this.templateElement.innerHTML
    afterWindow(() => window.Turbo.renderStreamMessage(streams))
}

// Many rows of one list leave in one go
// Usage: <turbo-stream action="leave_together" rows="library-collection-… library-collection-…"></turbo-stream>
StreamActions.leave_together = function() {
    leaveTogether((this.getAttribute('rows') ?? '').split(' ').map((id) => document.getElementById(id)).filter((row) => row !== null))
}

// Usage: <turbo-stream action="put_back" target="library-wishlist-…" within="wishlist-list-container"></turbo-stream>
StreamActions.put_back = function() {
    // The list is here, but was drawn anew without the card: the server knows it. On another page there is nothing to do
    if (putBack(this.getAttribute("target")) === false && document.getElementById(this.getAttribute("within")) !== null && window.Turbo) {
        window.Turbo.visit(window.location.href, { action: "replace" })
    }
}
