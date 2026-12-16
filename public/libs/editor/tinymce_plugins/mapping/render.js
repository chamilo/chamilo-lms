/* For licensing terms, see /license.txt */
;(function () {
  "use strict"

  function positive(value) {
    const number = Number(value)
    return Number.isFinite(number) && number > 0 ? number : 0
  }

  function fixedSize(image, dimension) {
    const style = image.style[dimension]
    if (style && /^\d+(?:\.\d+)?px$/.test(style)) return positive(parseFloat(style))
    return positive(image.getAttribute(dimension))
  }

  function referenceSize(map, image) {
    const width = positive(map.getAttribute("data-chamilo-map-width"))
    const height = positive(map.getAttribute("data-chamilo-map-height"))
    if (width && height) return [width, height]

    // Legacy Mapping authored coordinates at the configured image size, or the intrinsic size.
    const fixedWidth = fixedSize(image, "width")
    const fixedHeight = fixedSize(image, "height")
    const ratio = image.naturalWidth / image.naturalHeight
    return [fixedWidth || fixedHeight * ratio || image.naturalWidth,
      fixedHeight || fixedWidth / ratio || image.naturalHeight]
  }

  function initialize() {
    const images = Array.from(document.querySelectorAll("img[usemap]"))
    const maps = Array.from(document.querySelectorAll("map[name],map[id]"))

    maps.forEach((map) => {
      // Some imported documents initialize the existing image-map-resizer library themselves.
      if (typeof map._resize === "function") return
      const name = map.getAttribute("name") || map.id
      const owners = images.filter((image) => image.getAttribute("usemap") === `#${name}`)
      // A single native map cannot have different coordinates for multiple image sizes.
      if (owners.length !== 1 || maps.filter((item) => (item.getAttribute("name") || item.id) === name).length !== 1) return
      const image = owners[0]
      const areas = Array.from(map.querySelectorAll("area[coords]")).map((area) => ({
        area,
        shape: (area.getAttribute("shape") || "rect").toLowerCase(),
        coords: area.getAttribute("coords").trim().split(/[\s,]+/).map(Number),
      }))
      let reference

      function resize() {
        if (!image.naturalWidth || !image.naturalHeight || !image.width || !image.height) return
        reference ||= referenceSize(map, image)
        const [width, height] = reference
        const scaleX = image.width / width
        const scaleY = image.height / height
        if (!Number.isFinite(scaleX) || !Number.isFinite(scaleY)) return

        areas.forEach(({ area, shape, coords }) => {
          if (!coords.length || coords.some((number) => !Number.isFinite(number))) return
          if (!["rect", "rectangle", "circle", "circ", "poly", "polygon"].includes(shape)) return
          const circle = shape === "circle" || shape === "circ"
          if (circle && coords.length !== 3) return
          const scaled = coords.map((number, index) => Math.round(number * (
            circle && index === 2 ? Math.min(scaleX, scaleY) : index % 2 === 0 ? scaleX : scaleY
          )))
          const value = scaled.join(",")
          if (area.getAttribute("coords") !== value) area.setAttribute("coords", value)
        })
      }

      image.addEventListener("load", resize)
      if (typeof ResizeObserver !== "undefined") {
        const observer = new ResizeObserver(resize)
        observer.observe(image)
      } else {
        window.addEventListener("resize", resize)
      }
      resize()
    })
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initialize, { once: true })
  } else {
    initialize()
  }
})()
