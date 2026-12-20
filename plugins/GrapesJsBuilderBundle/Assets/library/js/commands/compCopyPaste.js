// copied from: https://github.com/GrapesJS/grapesjs/issues/1855

import ContentService from '../preset-mautic/content.service';

const TYPE_SELECTOR = /^\[data-gjs-type=(?:"([^"]+)"|'([^']+)'|([^\]\s]+))\]$/;

// grapesjs-mjml's mj-column draggable selector omits mj-group even though
// mj-group accepts mj-column and MJML allows columns inside groups.
const MJML_ADDITIONAL_PARENTS = {
  'mj-column': ['mj-group'],
};

function selectorMatchesType(selector, type) {
  if (Array.isArray(selector)) {
    return selector.some((item) => selectorMatchesType(item, type));
  }

  if (typeof selector !== 'string') {
    return null;
  }

  let hasTypeSelector = false;
  for (const part of selector.split(',')) {
    const match = part.trim().match(TYPE_SELECTOR);
    if (match) {
      hasTypeSelector = true;
      if ((match[1] || match[2] || match[3]) === type) {
        return true;
      }
    }
  }

  return hasTypeSelector ? false : null;
}

export default class CompCopyPaste {
  static storage_key = 'preset-mautic:grapesjs-clipboard';
  editor;

  // COPY PASTE COMPONENTS/STYLE BETWEEN PAGES
  getStyles(components) {
    // recurse down through components and store styles in temp attribute
    components.forEach((component) => {
      const recurse = (comp) => {
        // if component has any styling
        if (Object.keys(comp.getStyle()).length !== 0) comp.attributes.savedStyle = comp.getStyle();
        if (comp.get('components').length) {
          comp.get('components').forEach((child) => {
            recurse(child);
          });
        }
      };
      recurse(component);
    });
    return components;
  }

  setStyles(component) {
    // recurse down and re-apply style back to components
    const recurse = (comp) => {
      if ('savedStyle' in comp.attributes) {
        comp.setStyle(comp.attributes.savedStyle);
        delete comp.attributes.savedStyle;
      }
      if (comp.attributes.components.length) {
        comp.attributes.components.forEach((child) => {
          recurse(child);
        });
      }
    };
    recurse(component);
  }

  newCopy(selected) {
    window.localStorage.setItem(CompCopyPaste.storage_key, JSON.stringify(selected));
  }

  clearCopy() {
    try {
      window.localStorage.removeItem(CompCopyPaste.storage_key);
    } catch {
      // Storage may be unavailable; clearing a stale clipboard is best effort.
    }
  }

  getComponentType(component) {
    if (!component) return '';
    return (typeof component.get === 'function' ? component.get('type') : component.type) || '';
  }

  isAllowedByConstraint(constraint, type) {
    if (constraint === undefined || constraint === null) return true;
    if (typeof constraint === 'function') return true;
    const matched = selectorMatchesType(constraint, type);
    return matched === null ? Boolean(constraint) : matched;
  }

  // Components.add() does not enforce drag/drop constraints, so verify that the
  // target accepts the copied component and that the component accepts that parent
  // (e.g. mj-text is only valid inside mj-column or mj-hero).
  canPasteInto(parent, components) {
    if (!parent) return false;
    if (!ContentService.isMjmlMode(this.editor)) return true;

    const parentType = this.getComponentType(parent);
    if (!parentType) return false;

    const droppable = typeof parent.get === 'function' ? parent.get('droppable') : undefined;
    return components.every((component) => {
      const componentType = this.getComponentType(component);
      if (!componentType) return false;
      if (!this.isAllowedByConstraint(droppable, componentType)) return false;

      const typeDef = this.editor.Components.getType(componentType);
      const defaults = typeDef?.model?.prototype?.defaults || {};
      const draggable = defaults.draggable !== undefined ? defaults.draggable : component.draggable;
      if (this.isAllowedByConstraint(draggable, parentType)) return true;
      const additionalParents = MJML_ADDITIONAL_PARENTS[componentType] || [];
      return additionalParents.includes(parentType);
    });
  }

  getMjmlBody() {
    const wrapper = this.editor.getWrapper();
    if (!wrapper) return null;
    return wrapper.is('mj-body') ? wrapper : wrapper.findFirstType('mj-body');
  }

  pasteAsSiblings(selected, components) {
    const index = selected.index();
    // Invert the order so last item gets added first and gets pushed down as others get added.
    const reversed = [...components].reverse();
    const currentSelection = selected.collection;
    reversed.forEach((comp) => {
      if (currentSelection) {
        const added = currentSelection.add(comp, { at: index + 1 });
        this.editor.trigger('component:paste', added);
        this.setStyles(added);
      }
    });
    selected.emitUpdate();
  }

  pasteInto(parent, components) {
    const added = parent.append(components);
    const addedComponents = Array.isArray(added) ? added : [added];
    addedComponents.filter(Boolean).forEach((comp) => {
      this.editor.trigger('component:paste', comp);
      this.setStyles(comp);
    });
  }

  warnInvalidPasteTarget() {
    // eslint-disable-next-line no-console
    console.warn(
      'Cannot paste the copied component here: the target cannot contain it in valid MJML.'
    );
  }

  pasteMjml(selected, components) {
    const selectedType = this.getComponentType(selected);
    const isRootTarget = !selected || selectedType === 'wrapper' || selectedType === 'mjml';

    if (isRootTarget) {
      const mjmlBody = this.getMjmlBody();
      if (!mjmlBody || !this.canPasteInto(mjmlBody, components)) {
        this.warnInvalidPasteTarget();
        return;
      }
      this.pasteInto(mjmlBody, components);
      return;
    }

    const parent = selected.parent();
    if (parent && this.canPasteInto(parent, components)) {
      this.pasteAsSiblings(selected, components);
      return;
    }

    if (this.canPasteInto(selected, components)) {
      this.pasteInto(selected, components);
      return;
    }

    this.warnInvalidPasteTarget();
  }

  newPaste(selected) {
    let components = JSON.parse(window.localStorage.getItem(CompCopyPaste.storage_key));
    if (components) {
      if (ContentService.isMjmlMode(this.editor)) {
        this.pasteMjml(selected, components);
        return;
      }

      if (selected && selected.attributes.type !== 'wrapper') {
        this.pasteAsSiblings(selected, components);
      } else {
        components = this.editor.addComponents(components);
        components.forEach((comp) => {
          this.setStyles(comp);
        });
      }
    }
  }

  // Sort components back into document order, regardless of selection order.
  sortByDocumentOrder(components) {
    const { DOCUMENT_POSITION_FOLLOWING, DOCUMENT_POSITION_PRECEDING } = Node;

    // Resolve each element once instead of on every comparison.
    const entries = components.map((component) => ({
      component,
      el: component.getEl?.() ?? null,
    }));

    const compare = (a, b) => {
      // Unrendered components sort last, keeping the comparator consistent.
      if (!a.el || !b.el) return (a.el ? 0 : 1) - (b.el ? 0 : 1);

      const position = a.el.compareDocumentPosition(b.el);
      // eslint-disable-next-line no-bitwise
      if (position & DOCUMENT_POSITION_FOLLOWING) return -1;
      // eslint-disable-next-line no-bitwise
      if (position & DOCUMENT_POSITION_PRECEDING) return 1;
      return 0;
    };

    return entries.sort(compare).map(({ component }) => component);
  }

  constructor(editor) {
    if (!editor) {
      throw new Error('no editor');
    }
    this.editor = editor;
  }

  addCommand() {
    this.editor.Commands.add('core:copy', (ed) => {
      const selected = this.getStyles([...ed.getSelectedAll()]);
      // In MJML mode, multi-select copy is scoped to sections, wrappers, and heroes;
      // mixed selections are allowed in the canvas, but any other type is silently
      // dropped here. A single selection may be any copyable MJML component so text,
      // images, buttons, and other content blocks can still be copied. Other modes
      // (e.g. landing pages, which have no MJML types) keep the original behaviour of
      // copying any copyable component.
      const copyableTypes = new Set(['mj-section', 'mj-wrapper', 'mj-hero']);
      const isMjmlMultiSelect = ContentService.isMjmlMode(ed) && selected.length > 1;
      let filteredSelected = selected.filter(
        (item) =>
          item.attributes.copyable && (!isMjmlMultiSelect || copyableTypes.has(item.get('type')))
      );
      if (filteredSelected.length) {
        filteredSelected = this.sortByDocumentOrder(filteredSelected);
        this.newCopy(filteredSelected);
      } else {
        this.clearCopy();
      }
    });

    this.editor.Commands.add('core:paste', (ed) => {
      // Paste always targets a single selected component (section or wrapper) as the anchor point.
      // If multiple components are still selected, bail out rather than guessing a target.
      if (ed.getSelectedAll().length > 1) {
        // eslint-disable-next-line no-console
        console.warn('Paste requires a single selected target.');
        return;
      }
      const selected = ed.getSelected();
      this.newPaste(selected);
    });
  }
}
