/**
 * Normalize encoded CSS double-quoted strings in HTML style attributes.
 * Preserve markup outside style attributes and leave ambiguous values unchanged.
 */
export default function normalizeInlineStyleEntities(mjml) {
  const doubleQuote = /&(?:quot|QUOT|#0*34|#[xX]0*22);/;
  if (typeof mjml !== 'string' || !doubleQuote.test(mjml)) {
    return mjml;
  }

  const normalizeStyle = (value) => {
    if (!doubleQuote.test(value)) {
      return value;
    }

    // Unknown references can hide CSS syntax. Bare ampersands (such as R&D)
    // are literal; incomplete numeric and quote references remain ambiguous.
    const references = value.match(/&(?:#[^\s&;]*;?|[a-z][a-z0-9]*;|quot|apos|amp)/gi) || [];
    // HTML named references are case-sensitive; only numeric x/X is interchangeable.
    if (
      references.some(
        (reference) => !/^&(?:quot|QUOT|apos|amp|AMP|#0*(?:34|39)|#[xX]0*(?:22|27));$/.test(reference)
      )
    ) {
      return value;
    }

    const tokens =
      value.match(/&(?:quot|QUOT|apos|amp|AMP);|&#(?:0*(?:34|39)|[xX]0*(?:22|27));|[\s\S]/g) || [];
    let quote = null;
    let converting = false;
    let output = '';

    for (let index = 0; index < tokens.length; index += 1) {
      const token = tokens[index];
      let character = token;
      if (token.length > 1) {
        character = doubleQuote.test(token) ? '"' : /^&(?:amp|AMP);$/.test(token) ? '&' : "'";
      }

      if (!quote && token === '/' && tokens[index + 1] === '*') {
        const start = index;
        index += 2;
        while (index < tokens.length && !(tokens[index] === '*' && tokens[index + 1] === '/')) {
          index += 1;
        }
        if (index >= tokens.length) {
          return value;
        }
        const comment = tokens.slice(start, index + 2).join('');
        // A literal HTML double quote would need re-encoding when the attribute
        // delimiter changes. Preserve the whole value to keep comments verbatim.
        if (comment.includes('"')) {
          return value;
        }
        output += comment;
        index += 1;
      } else if (character === '\\') {
        // Copy escapes verbatim, including escaped quotes and paired backslashes.
        if (index + 1 >= tokens.length) {
          return value;
        }
        output += token + tokens[index + 1];
        index += 1;
      } else if (quote && /[\r\n\f]/.test(character)) {
        return value;
      } else if (character === quote) {
        output += converting ? "'" : token;
        quote = null;
        converting = false;
      } else if (!quote && (character === '"' || character === "'")) {
        quote = character;
        converting = character === '"';
        output += converting ? "'" : token;
      } else {
        output += converting && character === "'" ? `\\${token}` : token;
      }
    }

    return quote ? value : output;
  };

  const normalizeTag = (tag) =>
    tag.replace(/(\s[^\s=/>]+\s*=\s*)(["'])([\s\S]*?)\2/g, (match, prefix, quote, value) => {
      if (!/^\sstyle\s*=\s*$/i.test(prefix)) {
        return match;
      }

      const normalized = normalizeStyle(value);
      // CSS backslashes cannot escape HTML delimiters. MJML also expects double quotes here.
      return normalized === value ? match : `${prefix}"${normalized.replace(/"/g, '&quot;')}"`;
    });

  let output = '';
  let cursor = 0;
  let rawText = null;

  while (cursor < mjml.length) {
    if (rawText) {
      // HTML raw-text/RCDATA bodies contain text, even when it resembles tags.
      // Be conservative for noscript regardless of the eventual scripting mode.
      const close =
        rawText === 'plaintext'
          ? -1
          : mjml.slice(cursor).search(new RegExp(`</${rawText}(?=[\\t\\n\\f\\r />])`, 'i'));
      if (close < 0) {
        return output + mjml.slice(cursor);
      }
      output += mjml.slice(cursor, cursor + close);
      cursor += close;
      rawText = null;
    }

    const start = mjml.indexOf('<', cursor);
    if (start < 0) {
      return output + mjml.slice(cursor);
    }

    output += mjml.slice(cursor, start);

    if (mjml.startsWith('<!--', start)) {
      const end = mjml.indexOf('-->', start + 4);
      if (end < 0) {
        return output + mjml.slice(start);
      }
      output += mjml.slice(start, end + 3);
      cursor = end + 3;
      continue;
    }

    if (mjml.startsWith('<![CDATA[', start)) {
      const end = mjml.indexOf(']]>', start + 9);
      if (end < 0) {
        return output + mjml.slice(start);
      }
      output += mjml.slice(start, end + 3);
      cursor = end + 3;
      continue;
    }

    let end = start + 1;
    let quote = null;

    for (; end < mjml.length; end++) {
      const character = mjml[end];
      if (quote) {
        if (character === quote) {
          quote = null;
        }
      } else if (character === '"' || character === "'") {
        quote = character;
      } else if (character === '>') {
        break;
      }
    }

    if (end >= mjml.length) {
      return output + mjml.slice(start);
    }

    const tag = mjml.slice(start, end + 1);
    output += /^<[a-z][\w:-]*(?=\s|\/?>)/i.test(tag) ? normalizeTag(tag) : tag;

    const rawElement = tag.match(
      /^<(mj-style|style|script|xmp|iframe|noembed|noframes|textarea|title|noscript|plaintext)(?=\s|\/?>)/i
    );
    if (rawElement) {
      const name = rawElement[1].toLowerCase();
      // HTML ignores the self-closing slash on these non-void elements.
      if (name !== 'mj-style' || !/\/\s*>$/.test(tag)) {
        rawText = name;
      }
    }

    cursor = end + 1;
  }

  return output;
}
