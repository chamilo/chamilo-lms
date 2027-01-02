/* For licensing terms, see /license.txt */
;(function () {
  "use strict"

  const shapes = { rect: "Rectangle", circle: "Circle", poly: "Polygon", default: "Default" }
  let nextDialog = 0

  // TinyMCE has its own language packs, independent from Vue and Symfony catalogs.
  const messages = {
    es: {
      "Image map": "Mapa de imagen",
      "Image map editor": "Editor de mapas de imagen",
      "Select a loaded image first.": "Selecciona primero una imagen cargada.",
      "This image map name is ambiguous.": "El nombre de este mapa de imagen es ambiguo.",
      "This image map contains unsupported content.": "Este mapa de imagen contiene contenido no compatible.",
      "Select a shape and click the image to define its coordinates, or enter them manually.":
        "Selecciona una forma y haz clic en la imagen para definir sus coordenadas, o introdúcelas manualmente.",
      "Rectangle: two opposite corners; circle: center and edge; polygon: three or more points.":
        "Rectángulo: dos esquinas opuestas; círculo: centro y borde; polígono: tres o más puntos.",
      "Image preview": "Vista previa de la imagen",
      Areas: "Zonas",
      Shape: "Forma",
      Rectangle: "Rectángulo",
      Circle: "Círculo",
      Polygon: "Polígono",
      Default: "Predeterminada",
      Coordinates: "Coordenadas",
      "Alternative text": "Texto alternativo",
      Title: "Título",
      Target: "Destino",
      "Current window": "Ventana actual",
      "New window": "Nueva ventana",
      "New area": "Nueva zona",
      "Add or update area": "Añadir o actualizar zona",
      "Remove area": "Eliminar zona",
      "Enter valid coordinates for the selected shape.": "Introduce coordenadas válidas para la forma seleccionada.",
      "Enter a valid URL.": "Introduce una URL válida.",
      "Enter alternative text for the area.": "Introduce un texto alternativo para la zona.",
      Cancel: "Cancelar",
      Save: "Guardar",
    },
    fr: {
      "Image map": "Zones sur image",
      "Image map editor": "Éditeur de zones sur image",
      "Select a loaded image first.": "Sélectionnez d'abord une image chargée.",
      "This image map name is ambiguous.": "Le nom de cette carte d'image est ambigu.",
      "This image map contains unsupported content.": "Cette carte d'image contient du contenu non pris en charge.",
      "Select a shape and click the image to define its coordinates, or enter them manually.":
        "Sélectionnez une forme et cliquez sur l'image pour définir ses coordonnées, ou saisissez-les manuellement.",
      "Rectangle: two opposite corners; circle: center and edge; polygon: three or more points.":
        "Rectangle : deux coins opposés ; cercle : centre et bord ; polygone : trois points ou plus.",
      "Image preview": "Aperçu de l'image",
      Areas: "Zones",
      Shape: "Forme",
      Rectangle: "Rectangle",
      Circle: "Cercle",
      Polygon: "Polygone",
      Default: "Par défaut",
      Coordinates: "Coordonnées",
      "Alternative text": "Texte alternatif",
      Title: "Titre",
      Target: "Cible",
      "Current window": "Fenêtre actuelle",
      "New window": "Nouvelle fenêtre",
      "New area": "Nouvelle zone",
      "Add or update area": "Ajouter ou modifier une zone",
      "Remove area": "Supprimer la zone",
      "Enter valid coordinates for the selected shape.": "Saisissez des coordonnées valides pour la forme sélectionnée.",
      "Enter a valid URL.": "Saisissez une URL valide.",
      "Enter alternative text for the area.": "Saisissez un texte alternatif pour la zone.",
      Cancel: "Annuler",
      Save: "Enregistrer",
    },
  }

  function translate(editor, value) {
    const language = String(editor.getParam("language", "en")).toLowerCase().split(/[-_]/)[0]
    return messages[language]?.[value] || editor.translate(value)
  }

  function normalizeShape(shape) {
    return ({ rectangle: "rect", circ: "circle", polygon: "poly" })[shape] || shape || "rect"
  }

  function parseCoordinates(value) {
    if (!String(value).trim()) return []
    return String(value).trim().split(/[\s,]+/).map(Number)
  }

  function validCoordinates(shape, coords, width, height) {
    if (shape === "default") return coords.length === 0
    if (coords.some((value) => !Number.isInteger(value) || value < 0)) return false
    if (shape === "circle") {
      return coords.length === 3 && coords[0] <= width && coords[1] <= height &&
        coords[2] > 0 && coords[2] <= Math.max(width, height)
    }
    if (shape === "rect" && (coords.length !== 4 || coords[0] >= coords[2] || coords[1] >= coords[3])) return false
    if (shape === "poly" && (coords.length < 6 || coords.length % 2 !== 0)) return false
    if (shape !== "rect" && shape !== "poly") return false
    return coords.every((value, index) => value <= (index % 2 === 0 ? width : height))
  }

  function safeLink(value, base) {
    const href = String(value || "").trim()
    if (!href || /[\u0000-\u001f\u007f]/.test(href)) return false
    try {
      return ["http:", "https:", "mailto:", "tel:"].includes(new URL(href, base).protocol)
    } catch (error) {
      return false
    }
  }

  function fixedSize(image, dimension) {
    const style = image.style[dimension]
    if (/^\d+(?:\.\d+)?px$/.test(style)) return parseFloat(style)
    return Number(image.getAttribute(dimension)) || 0
  }

  function referenceSize(map, image) {
    const width = Number(map?.getAttribute("data-chamilo-map-width"))
    const height = Number(map?.getAttribute("data-chamilo-map-height"))
    if (width > 0 && height > 0 && Number.isFinite(width) && Number.isFinite(height)) return [width, height]
    if (!map) return [image.width || image.naturalWidth, image.height || image.naturalHeight]
    const fixedWidth = fixedSize(image, "width")
    const fixedHeight = fixedSize(image, "height")
    const ratio = image.naturalWidth / image.naturalHeight
    return [fixedWidth || fixedHeight * ratio || image.naturalWidth,
      fixedHeight || fixedWidth / ratio || image.naturalHeight]
  }

  function selectedImage(editor) {
    const node = editor.selection.getNode()
    if (!node) return null
    if (node.nodeName === "AREA") {
      const map = node.closest("map")
      const images = map ? Array.from(editor.getBody().querySelectorAll("img[usemap]")).filter(
        (image) => image.getAttribute("usemap") === `#${mapName(map)}`,
      ) : []
      return images.length === 1 ? images[0] : null
    }
    const image = node.nodeName === "FIGURE" && node.querySelectorAll("img").length === 1
      ? node.querySelector("img") : node
    return image.nodeName === "IMG" && !image.hasAttribute("data-mce-object") ? image : null
  }

  function mapName(map) {
    return map.getAttribute("name") || map.id
  }

  function uniqueName(doc) {
    let name
    do {
      name = `chamilo-map-${Date.now().toString(36)}-${(++nextDialog).toString(36)}`
    } while (doc.getElementById(name) || Array.from(doc.querySelectorAll("map[name]")).some((map) => mapName(map) === name))
    return name
  }

  function openMapEditor(editor) {
    const image = selectedImage(editor)
    const tr = (value) => translate(editor, value)
    if (!image || !image.naturalWidth || !image.naturalHeight) {
      editor.windowManager.alert(tr("Select a loaded image first."))
      return
    }
    const doc = editor.getDoc()
    const usemap = image.getAttribute("usemap") || ""
    const matchingMaps = Array.from(doc.querySelectorAll("map")).filter((map) => `#${mapName(map)}` === usemap)
    if (matchingMaps.length > 1) {
      editor.windowManager.alert(tr("This image map name is ambiguous."))
      return
    }
    const oldMap = matchingMaps[0] || null
    const shared = oldMap && Array.from(doc.querySelectorAll("img[usemap]")).some(
      (node) => node !== image && node.getAttribute("usemap") === usemap,
    )
    const [rawWidth, rawHeight] = referenceSize(oldMap, image)
    const width = Math.max(1, Math.round(rawWidth))
    const height = Math.max(1, Math.round(rawHeight))
    const areas = oldMap ? Array.from(oldMap.querySelectorAll("area")).map((area) => ({
      shape: normalizeShape((area.getAttribute("shape") || "rect").toLowerCase()),
      coords: parseCoordinates(area.getAttribute("coords") || ""),
      href: area.getAttribute("href") || "",
      alt: area.getAttribute("alt") || "",
      title: area.getAttribute("title") || "",
      target: area.getAttribute("target") || "",
      original: area,
    })) : []
    // Do not silently discard unknown legacy shapes or non-area content.
    if (oldMap && (areas.some((area) => !Object.hasOwn(shapes, area.shape)) ||
      Array.from(oldMap.children).some((child) => child.tagName !== "AREA"))) {
      editor.windowManager.alert(tr("This image map contains unsupported content."))
      return
    }

    let selected = -1
    let points = []
    let dirty = false
    let changed = false
    let panel
    const panelId = `chamilo-image-map-dialog-${++nextDialog}`

    function save(api) {
      if (!panel || !doc.body.contains(image)) return
      if (dirty && !applyArea()) return
      if (!changed) {
        api.close()
        return
      }
      if (areas.some((area) => area.href && !safeLink(area.href, doc.baseURI))) {
        showError("Enter a valid URL.")
        return
      }
      editor.undoManager.transact(() => {
        if (!areas.length) {
          image.removeAttribute("usemap")
          if (oldMap && !shared) oldMap.remove()
          return
        }
        const name = oldMap && !shared ? mapName(oldMap) : uniqueName(doc)
        const map = oldMap ? oldMap.cloneNode(false) : doc.createElement("map")
        map.setAttribute("name", name)
        if (!oldMap || shared || !map.id) map.setAttribute("id", name)
        map.setAttribute("data-chamilo-map-width", String(width))
        map.setAttribute("data-chamilo-map-height", String(height))
        areas.forEach((area) => {
          // The clone keeps the attributes that this dialog does not edit (class, id, accesskey...).
          const node = area.original ? area.original.cloneNode(false) : doc.createElement("area")
          if (!area.original || area.edited) {
            const attributes = { shape: area.shape, coords: area.coords.join(","), href: area.href, title: area.title, target: area.target }
            Object.entries(attributes).forEach(([name, value]) => {
              if (value) node.setAttribute(name, value)
              else node.removeAttribute(name)
            })
            node.setAttribute("alt", area.alt)
            // TinyMCE serializes its own copy of the URL instead of href.
            node.removeAttribute("data-mce-href")
          }
          if (area.target && !["_self", "_parent", "_top"].includes(area.target)) {
            node.setAttribute("rel", "noopener noreferrer")
          }
          map.appendChild(node)
        })
        if (oldMap && !shared) oldMap.replaceWith(map)
        else doc.body.appendChild(map)
        image.setAttribute("usemap", `#${name}`)
      })
      editor.nodeChanged()
      editor.fire("change")
      api.close()
    }

    // All user-provided values are assigned as DOM properties, never interpolated into HTML.
    editor.windowManager.open({
      title: tr("Image map editor"),
      size: "large",
      body: { type: "panel", items: [{ type: "htmlpanel", html: `<div id="${panelId}"></div>` }] },
      buttons: [{ type: "cancel", text: tr("Cancel") }, { type: "submit", text: tr("Save"), primary: true }],
      onSubmit: save,
    })
    panel = document.getElementById(panelId)
    if (!panel) return
    const ui = panel.ownerDocument

    function element(tag, parent, text) {
      const node = ui.createElement(tag)
      if (text) node.textContent = tr(text)
      parent.appendChild(node)
      return node
    }
    function field(label, tag, parent = panel) {
      const wrapper = element("label", parent)
      wrapper.style.cssText = "display:block;min-width:0;margin:0 0 8px;"
      element("span", wrapper, label).style.cssText = "display:block;margin-bottom:3px;font-weight:600;"
      const input = element(tag, wrapper)
      input.name = `image-map-${label.toLowerCase().replace(/[^a-z]+/g, "-")}`
      input.setAttribute("aria-label", tr(label))
      input.className = "tox-textfield"
      input.style.cssText = "width:100%;min-width:0;box-sizing:border-box;"
      return input
    }
    function option(select, value, label) {
      const node = element("option", select)
      node.value = value
      node.textContent = label
    }
    function button(parent, label, action) {
      const node = element("button", parent, label)
      node.type = "button"
      node.className = "tox-button tox-button--secondary"
      node.style.whiteSpace = "normal"
      node.addEventListener("click", action)
      return node
    }

    // Keep the preview and area properties side by side on desktop, and stack
    // them on narrow dialogs without changing the coordinate system or form logic.
    panel.style.cssText = "display:flex;flex-wrap:wrap;align-items:flex-start;gap:16px;min-width:0;"
    const preview = element("div", panel)
    preview.style.cssText = "flex:1 1 420px;min-width:min(100%,300px);"
    const properties = element("div", panel)
    properties.style.cssText = "flex:1 1 330px;min-width:min(100%,300px);"

    const instructions = element("p", preview, "Select a shape and click the image to define its coordinates, or enter them manually.")
    instructions.style.cssText = "margin:0 0 4px;line-height:1.4;"
    element("p", preview, "Rectangle: two opposite corners; circle: center and edge; polygon: three or more points.").style.cssText = "margin:0 0 10px;line-height:1.4;"
    const stage = element("div", preview)
    stage.style.cssText = "padding:8px;border:1px solid rgba(128,128,128,.35);border-radius:4px;box-sizing:border-box;"
    const canvas = element("canvas", stage)
    const scale = Math.min(1, 760 / width, 360 / height)
    canvas.width = Math.max(1, Math.round(width * scale))
    canvas.height = Math.max(1, Math.round(height * scale))
    canvas.style.cssText = "display:block;max-width:100%;height:auto;margin:auto;cursor:crosshair;"
    canvas.setAttribute("aria-label", tr("Image preview"))
    canvas.setAttribute("role", "img")
    const ctx = canvas.getContext("2d")

    function fieldRow() {
      const row = element("div", properties)
      row.style.cssText = "display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,140px),1fr));gap:8px;"
      return row
    }
    const list = field("Areas", "select", properties)
    const geometry = fieldRow()
    const shape = field("Shape", "select", geometry)
    Object.entries(shapes).forEach(([value, label]) => option(shape, value, tr(label)))
    const coords = field("Coordinates", "input", geometry)
    const href = field("URL", "input", properties)
    const descriptions = fieldRow()
    const alt = field("Alternative text", "input", descriptions)
    const title = field("Title", "input", descriptions)
    const target = field("Target", "select", properties)
    option(target, "", tr("Current window"))
    option(target, "_blank", tr("New window"))
    option(target, "_self", "_self")
    option(target, "_parent", "_parent")
    option(target, "_top", "_top")
    const actions = element("div", properties)
    actions.style.cssText = "display:flex;flex-wrap:wrap;gap:6px;align-items:center;"
    const error = element("p", properties)
    error.setAttribute("role", "alert")
    error.style.cssText = "color:#b91c1c;margin-top:6px;overflow-wrap:anywhere;"

    function showError(message) {
      error.textContent = message ? tr(message) : ""
    }
    function drawArea(area, color) {
      const c = area.coords
      if (!c.length || c.some((number) => !Number.isFinite(number))) return
      const sx = canvas.width / width
      const sy = canvas.height / height
      ctx.beginPath()
      if (area.shape === "rect" && c.length === 4) ctx.rect(c[0]*sx, c[1]*sy, (c[2]-c[0])*sx, (c[3]-c[1])*sy)
      else if (area.shape === "circle" && c.length === 3 && c[2] > 0) ctx.ellipse(c[0]*sx, c[1]*sy, c[2]*sx, c[2]*sy, 0, 0, Math.PI*2)
      else if (area.shape === "poly" && c.length >= 4) {
        ctx.moveTo(c[0]*sx, c[1]*sy)
        for (let i = 2; i+1 < c.length; i += 2) ctx.lineTo(c[i]*sx, c[i+1]*sy)
        if (c.length >= 6) ctx.closePath()
      } else return
      ctx.strokeStyle = color
      ctx.lineWidth = 2
      ctx.stroke()
    }
    function redraw() {
      if (!ctx) return
      ctx.clearRect(0, 0, canvas.width, canvas.height)
      ctx.drawImage(image, 0, 0, canvas.width, canvas.height)
      areas.forEach((area, index) => { if (index !== selected) drawArea(area, "#2563eb") })
      drawArea({ shape: shape.value, coords: parseCoordinates(coords.value) }, "#dc2626")
      points.forEach(([x, y]) => {
        ctx.fillStyle = "#dc2626"
        ctx.fillRect(x * canvas.width / width - 2, y * canvas.height / height - 2, 5, 5)
      })
    }
    function refreshList() {
      list.replaceChildren()
      option(list, "-1", tr("New area"))
      areas.forEach((area, index) => option(list, String(index), `${index + 1}. ${area.alt || area.title || tr(shapes[area.shape])}`))
      list.value = String(selected)
    }
    function loadArea(index) {
      selected = index
      const area = areas[index] || { shape: "rect", coords: [], href: "", alt: "", title: "", target: "" }
      shape.value = area.shape
      coords.value = area.coords.join(",")
      href.value = area.href
      alt.value = area.alt
      title.value = area.title
      if (!Array.from(target.options).some((item) => item.value === area.target)) option(target, area.target, area.target)
      target.value = area.target
      points = []
      dirty = false
      showError("")
      refreshList()
      redraw()
    }
    function applyArea() {
      const area = { shape: shape.value, coords: parseCoordinates(coords.value), href: href.value.trim(),
        alt: alt.value.trim(), title: title.value.trim(), target: target.value }
      if (!validCoordinates(area.shape, area.coords, width, height)) {
        showError("Enter valid coordinates for the selected shape.")
        return false
      }
      if (!safeLink(area.href, doc.baseURI)) {
        showError("Enter a valid URL.")
        return false
      }
      if (!area.alt) {
        showError("Enter alternative text for the area.")
        return false
      }
      if (selected < 0) selected = areas.push(area) - 1
      else areas[selected] = { ...area, original: areas[selected].original, edited: true }
      changed = true
      loadArea(selected)
      return true
    }
    button(actions, "Add or update area", applyArea).className = "tox-button"
    button(actions, "New area", () => { if (!dirty || applyArea()) loadArea(-1) })
    button(actions, "Remove area", () => {
      if (selected >= 0) {
        areas.splice(selected, 1)
        changed = true
      }
      loadArea(-1)
    })
    list.addEventListener("change", () => {
      const index = Number(list.value)
      if (!dirty || applyArea()) loadArea(index)
      else list.value = String(selected)
    })
    shape.addEventListener("change", () => {
      points = []
      coords.value = ""
      dirty = true
      redraw()
    })
    for (const input of [coords, href, alt, title, target]) {
      input.addEventListener("input", () => { dirty = true; if (input === coords) points = []; redraw() })
      input.addEventListener("change", () => { dirty = true })
    }
    canvas.addEventListener("click", (event) => {
      if (shape.value === "default") return
      const bounds = canvas.getBoundingClientRect()
      const x = Math.max(0, Math.min(width, Math.round((event.clientX - bounds.left) * width / bounds.width)))
      const y = Math.max(0, Math.min(height, Math.round((event.clientY - bounds.top) * height / bounds.height)))
      if (shape.value !== "poly" && points.length >= 2) points = []
      points.push([x, y])
      if (shape.value === "rect" && points.length === 2) {
        const [[ax, ay], [bx, by]] = points
        coords.value = [Math.min(ax,bx),Math.min(ay,by),Math.max(ax,bx),Math.max(ay,by)].join(",")
      } else if (shape.value === "circle" && points.length === 2) {
        const [[ax, ay], [bx, by]] = points
        coords.value = [ax, ay, Math.round(Math.hypot(bx-ax,by-ay))].join(",")
      } else coords.value = points.flat().join(",")
      dirty = true
      redraw()
    })
    loadArea(areas.length ? 0 : -1)
  }

  // TinyMCE 5 instantiates plugins with new Plugin(editor, pluginUrl, editor.$).
  tinymce.PluginManager.add("mapping", function (editor) {
    editor.ui.registry.addButton("mapping", {
      text: translate(editor, "Image map"),
      tooltip: translate(editor, "Image map"),
      onAction: () => openMapEditor(editor),
    })
  })
})()
