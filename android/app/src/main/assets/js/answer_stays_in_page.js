// Put into Hotwire's own turbo.js by the app (AnswerStaysInPage.kt), right after it has made `window.turboNative`. Checked
// against Hotwire 1.4.1; the lines used are the same in 1.5.0.
//
// After a form Turbo already holds the next page as text and hands it to the adapter with "please open this". Hotwire sends
// it to the app and back as JSON inside JSON, on the app's main thread: 21 MB (a collection of 1,600 puzzles) ended the app.
// Here the app gets the question without the text, and the one visit it starts for that address gets the text back.
//
// The website does the same, and more (assets/native_kept_answer.js: it says the message of a page that was thrown away).
// Its wrapper lies around these functions and takes the text off first; then there is nothing to do here.
(() => {
  const KEPT_MS = 10 * 1000
  const KEPT_LENGTH = 5 * 1000 * 1000
  const adapter = Object.getPrototypeOf(window.turboNative)
  const propose = adapter.visitProposedToLocation
  const visit = adapter.visitLocationWithOptionsAndRestorationIdentifier
  let kept = null

  adapter.visitProposedToLocation = function(location, options) {
    kept = null

    if (typeof options?.response?.responseHTML !== "string") {
      return propose.call(this, location, options)
    }

    const { response: { statusCode, responseHTML }, ...others } = options

    // A longer page is loaded again rather than held twice
    if (responseHTML.length <= KEPT_LENGTH) {
      const answer = { address: String(location), response: { statusCode, responseHTML } }
      kept = answer
      setTimeout(() => { if (kept === answer) kept = null }, KEPT_MS)
    }

    return propose.call(this, location, others)
  }

  adapter.visitLocationWithOptionsAndRestorationIdentifier = function(location, optionsJSON, restorationIdentifier) {
    const answer = kept
    const options = JSON.parse(optionsJSON)
    kept = null

    if (answer === null || options.response || options.action === "restore" || String(location) !== answer.address
      || Turbo.navigator.locationWithActionIsSamePage(new URL(location), options.action)) {
      return visit.call(this, location, optionsJSON, restorationIdentifier)
    }

    // Turbo's visit holds on to its answer until the next one
    document.addEventListener("turbo:load", () => { answer.response.responseHTML = "" }, { once: true })
    Turbo.navigator.startVisit(location, restorationIdentifier, { ...options, response: answer.response })
  }
})()
