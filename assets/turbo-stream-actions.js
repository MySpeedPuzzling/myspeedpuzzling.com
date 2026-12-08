import { StreamActions } from "@hotwired/turbo"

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

// Custom Turbo Stream action to go to another page of ours after a modal form saved (the modal closes first: a
// redirect answering a form inside `modal-frame` would only empty the frame). Only a path of this site is followed.
// Usage: <turbo-stream action="visit" url="/en/my-galleries/…"></turbo-stream>
StreamActions.visit = function() {
    const url = this.getAttribute("url") || ""
    if (url.startsWith("/") && !url.startsWith("//") && window.Turbo) {
        window.Turbo.visit(url)
    }
}
