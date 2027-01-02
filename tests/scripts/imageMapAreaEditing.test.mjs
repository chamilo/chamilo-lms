import assert from "node:assert/strict"
import { readFileSync } from "node:fs"
import { test } from "node:test"
import { runInNewContext } from "node:vm"

const source = readFileSync(new URL("../../public/libs/editor/tinymce_plugins/mapping/plugin.js", import.meta.url), "utf8")

// The few DOM features that the dialog uses: the repository has no DOM library for Node.
class Node {
  constructor(tag, attributes = {}) {
    Object.assign(this, { nodeName: tag.toUpperCase(), tagName: tag.toUpperCase(), attributes: { ...attributes } })
    Object.assign(this, { children: [], listeners: {}, style: {}, value: "" })
  }
  get id() { return this.attributes.id || "" }
  get options() { return this.children }
  getAttribute(name) { return this.attributes[name] ?? null }
  hasAttribute(name) { return name in this.attributes }
  setAttribute(name, value) { this.attributes[name] = String(value) }
  removeAttribute(name) { delete this.attributes[name] }
  cloneNode() { return new Node(this.nodeName, this.attributes) }
  appendChild(child) { this.children.push(child); child.parent = this; return child }
  replaceChildren() { this.children = [] }
  replaceWith(node) { this.parent.children[this.parent.children.indexOf(this)] = node }
  addEventListener(name, listener) { this.listeners[name] = listener }
  getContext() { return null }
  all() { return this.children.flatMap((child) => [child, ...child.all()]) }
  contains(node) { return this.all().includes(node) }
  querySelectorAll(selector) {
    return this.all().filter((node) => node.nodeName === selector.replace(/\[.*/, "").toUpperCase())
  }
}

/** Opens the dialog on a map with the given areas, and returns its controls. */
function openDialog(areas) {
  const body = new Node("body")
  const image = body.appendChild(new Node("img", { usemap: "#map1" }))
  Object.assign(image, { naturalWidth: 200, naturalHeight: 100, width: 200, height: 100 })
  const map = body.appendChild(new Node("map", { name: "map1", id: "map1" }))
  areas.forEach((attributes) => map.appendChild(new Node("area", attributes)))

  const createElement = (tag) => new Node(tag)
  const panel = Object.assign(new Node("div"), { ownerDocument: { createElement } })
  let Plugin, button, dialog
  runInNewContext(source, {
    URL,
    document: { getElementById: () => panel },
    tinymce: { PluginManager: { add: (name, factory) => { Plugin = factory } } },
  })
  new Plugin({
    getParam: () => "en",
    translate: (value) => value,
    getBody: () => body,
    getDoc: () => ({ body, createElement, baseURI: "https://example.org/", querySelectorAll: (s) => body.querySelectorAll(s) }),
    selection: { getNode: () => image },
    undoManager: { transact: (callback) => callback() },
    windowManager: { open: (definition) => { dialog = definition }, alert: assert.fail },
    nodeChanged() {},
    fire() {},
    ui: { registry: { addButton: (name, definition) => { button = definition } } },
  })
  button.onAction()

  return {
    fill(name, value) {
      const input = panel.all().find((node) => node.name === `image-map-${name}`)
      input.value = value
      input.listeners.input()
    },
    save() {
      let closed = false
      dialog.onSubmit({ close: () => { closed = true } })
      assert.ok(closed, "the dialog refused the area")
      return body.querySelectorAll("area").map((area) => area.attributes)
    },
  }
}

const legacyArea = {
  shape: "rect", coords: "20,20,100,80", href: "/old", alt: "Old", title: "Old title",
  class: "sound", id: "zone1", accesskey: "k", "data-mce-href": "/old",
}

// Chamilo 1.11 content relies on attributes that the dialog does not show.
test("updating an area keeps its unknown attributes", () => {
  const dialog = openDialog([legacyArea])
  dialog.fill("alternative-text", "New")
  const [area] = dialog.save()
  assert.equal(area.alt, "New")
  assert.deepEqual([area.class, area.id, area.accesskey], ["sound", "zone1", "k"])
})

test("updating an area replaces its URL and removes the fields that were emptied", () => {
  const dialog = openDialog([legacyArea])
  dialog.fill("url", "/new")
  dialog.fill("title", "")
  const [area] = dialog.save()
  assert.equal(area.href, "/new")
  // TinyMCE would save the old URL again from its own copy.
  assert.ok(!("data-mce-href" in area))
  assert.ok(!("title" in area))
})

test("updating an area leaves the other areas untouched", () => {
  const other = { shape: "circle", coords: "50,50,10", href: "/other", class: "other" }
  const dialog = openDialog([legacyArea, other])
  dialog.fill("alternative-text", "New")
  assert.deepEqual(dialog.save()[1], other)
})
