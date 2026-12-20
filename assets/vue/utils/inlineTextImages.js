// The editor stylesheet puts every image on its own centred line (.tiny-content img, and Tailwind's
// preflight outside of it), which breaks a sentence like "Click on <img> to see the video again" in two.
// An image that shares its paragraph with text is meant to flow with it, as it did in 1.11.
const TEXT_BLOCKS = "p, li, h1, h2, h3, h4, h5, h6, td, th, dt, dd, figcaption, label"

export function markInlineTextImages(selector) {
  document.querySelectorAll(selector).forEach((image) => {
    const block = image.closest(TEXT_BLOCKS)
    const hasText = null !== block && "" !== block.textContent.trim()

    image.toggleAttribute("data-inline-text-image", hasText)
  })
}
