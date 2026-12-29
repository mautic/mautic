const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const helperPath = path.resolve(
  __dirname,
  '../Assets/library/js/preset-mautic/mjml/normalize-inline-style-entities.js'
);

async function main() {
  const source = fs.readFileSync(helperPath, 'utf8');
  const url = `data:text/javascript;base64,${Buffer.from(source).toString('base64')}`;
  const { default: normalize } = await import(url);

  const codeRabbitCases = [
    ['NUMERIC_DECIMAL', 'font-family:&#34;Segoe UI&#34;;', "font-family:'Segoe UI';"],
    ['NUMERIC_HEX', 'font-family:&#x22;Segoe UI&#x22;;', "font-family:'Segoe UI';"],
    [
      'CSS_COMMENT',
      'font-family:&quot;Segoe UI&quot;; /* note */ color:red;',
      "font-family:'Segoe UI'; /* note */ color:red;",
    ],
    [
      'RAW_AMPERSAND',
      "font-family:&quot;Segoe UI&quot;; content:'R&D';",
      "font-family:'Segoe UI'; content:'R&D';",
    ],
  ];

  const cases = [
    ...codeRabbitCases.map(([name, encoded, baseline]) => [
      `CODERABBIT_${name}_NORMALIZATION`,
      `<p style="${encoded}">x</p>`,
      `<p style="${baseline}">x</p>`,
    ]),
    [
      'BASIC',
      '<p style="font-family:&quot;Segoe UI&quot;, Arial;">x</p>',
      `<p style="font-family:'Segoe UI', Arial;">x</p>`,
    ],
    [
      'TEXT',
      '<mj-text>Example: style="font-family:&quot;Segoe UI&quot;"</mj-text>',
      '<mj-text>Example: style="font-family:&quot;Segoe UI&quot;"</mj-text>',
    ],
    [
      'COMMENT',
      '<!-- <p style="font-family:&quot;Segoe UI&quot;"> -->',
      '<!-- <p style="font-family:&quot;Segoe UI&quot;"> -->',
    ],
    [
      'MJ_STYLE',
      '<mj-style>p::after { content: "&quot;"; }</mj-style>',
      '<mj-style>p::after { content: "&quot;"; }</mj-style>',
    ],
    [
      'APOSTROPHE',
      '<p style="font-family:&quot;Bob\'s Font&quot;;">x</p>',
      `<p style="font-family:'Bob\\'s Font';">x</p>`,
    ],
    [
      'HREF',
      '<a href="?q=&quot;x&quot;" style="font-family:&quot;Segoe UI&quot;;">x</a>',
      `<a href="?q=&quot;x&quot;" style="font-family:'Segoe UI';">x</a>`,
    ],
    [
      'UNBALANCED',
      '<p style="font-family:&quot;Segoe UI;">x</p>',
      '<p style="font-family:&quot;Segoe UI;">x</p>',
    ],
    [
      'UPPERCASE_ENTITY',
      '<p style="font-family:&QUOT;Segoe UI&QUOT;;">x</p>',
      `<p style="font-family:'Segoe UI';">x</p>`,
    ],
    [
      'MIXED_CASE_ENTITY',
      '<p style="font-family:&QuOt;Segoe UI&qUoT;;">x</p>',
      '<p style="font-family:&QuOt;Segoe UI&qUoT;;">x</p>',
    ],
    [
      'CODERABBIT_MIXED_CASE_ENTITIES',
      '<p style="content:&quot;A&QuOt;B&qUoT;C R&D&quot;;">x</p>',
      '<p style="content:&quot;A&QuOt;B&qUoT;C R&D&quot;;">x</p>',
    ],
    [
      'CODERABBIT_RAW_TEXT_IN_MJ_RAW',
      `<mj-raw><style>.x::after {content:'<p style="font-family:&#34;X&#34;;">'}</style></mj-raw>`,
      `<mj-raw><style>.x::after {content:'<p style="font-family:&#34;X&#34;;">'}</style></mj-raw>`,
    ],
    [
      'REAL_STYLE_IN_MJ_RAW',
      '<mj-raw><p style="font-family:&#34;X&#34;;">x</p></mj-raw>',
      `<mj-raw><p style="font-family:'X';">x</p></mj-raw>`,
    ],
    [
      'GREATER_THAN_ATTRIBUTE',
      '<p data-condition="a > b" style="font-family:&quot;Segoe UI&quot;;">x</p>',
      `<p data-condition="a > b" style="font-family:'Segoe UI';">x</p>`,
    ],
    [
      'EXISTING_CSS_SINGLE_QUOTES',
      `<p style="font-family:'Arial', &quot;Segoe UI&quot;;">x</p>`,
      `<p style="font-family:'Arial', 'Segoe UI';">x</p>`,
    ],
    [
      'ENCODED_QUOTES_IN_CSS_STRING',
      `<p style="content:'&quot;Hello&quot;'; font-family:&quot;Segoe UI&quot;;">x</p>`,
      `<p style="content:'&quot;Hello&quot;'; font-family:'Segoe UI';">x</p>`,
    ],
    [
      'ENCODED_QUOTES_IN_ENCODED_CSS_STRING',
      `<p style="content:&apos;&quot;Hello&quot;&apos;; font-family:&quot;Segoe UI&quot;;">x</p>`,
      `<p style="content:&apos;&quot;Hello&quot;&apos;; font-family:'Segoe UI';">x</p>`,
    ],
    [
      'SINGLE_QUOTED_ATTRIBUTE',
      `<p style='font-family:&quot;Segoe UI&quot;, Arial;'>x</p>`,
      `<p style="font-family:'Segoe UI', Arial;">x</p>`,
    ],
    [
      'LITERAL_CSS_DOUBLE_QUOTES',
      `<p style='content:"Hello"; font-family:&quot;Segoe UI&quot;;'>x</p>`,
      `<p style="content:'Hello'; font-family:'Segoe UI';">x</p>`,
    ],
    [
      'STYLE_TEXT_IN_UNRELATED_ATTRIBUTE',
      `<p title='Example style="font-family:&quot;Segoe UI&quot;"' style="content:&quot;Hello&quot;;">x</p>`,
      `<p title='Example style="font-family:&quot;Segoe UI&quot;"' style="content:'Hello';">x</p>`,
    ],
    [
      'CSS_COMMENT',
      `<p style="/* &quot; */ font-family:&quot;Segoe UI&quot;;">x</p>`,
      `<p style="/* &quot; */ font-family:'Segoe UI';">x</p>`,
    ],
    [
      'CSS_COMMENT_CONTENTS_VERBATIM',
      String.raw`<p style="/* &quot; &#34; &#x22; &apos; ' \ */ font-family:&#34;Segoe UI&#x22;; /* ' */">x</p>`,
      String.raw`<p style="/* &quot; &#34; &#x22; &apos; ' \ */ font-family:'Segoe UI'; /* ' */">x</p>`,
    ],
    [
      'CSS_COMMENT_ONLY',
      `<p style="/* &quot; &#34; &#x22; ' */ color:red;">x</p>`,
      `<p style="/* &quot; &#34; &#x22; ' */ color:red;">x</p>`,
    ],
    [
      'RAW_DOUBLE_QUOTE_IN_CSS_COMMENT',
      `<p style='/* " */ font-family:&quot;Segoe UI&quot;;'>x</p>`,
      `<p style='/* " */ font-family:&quot;Segoe UI&quot;;'>x</p>`,
    ],
    [
      'UNTERMINATED_CSS_COMMENT',
      `<p style="font-family:&quot;Segoe UI&quot;; /* ' &quot;">x</p>`,
      `<p style="font-family:&quot;Segoe UI&quot;; /* ' &quot;">x</p>`,
    ],
    [
      'UNBALANCED_STRING_BEFORE_CSS_COMMENT',
      `<p style="content:&quot;unfinished; /* ' */">x</p>`,
      `<p style="content:&quot;unfinished; /* ' */">x</p>`,
    ],
    [
      'UNTERMINATED_CSS_STRING',
      `<p style="font-family:&quot;Segoe UI&quot;; content:'unfinished;">x</p>`,
      `<p style="font-family:&quot;Segoe UI&quot;; content:'unfinished;">x</p>`,
    ],
    [
      'UNTERMINATED_ATTRIBUTE',
      `<p style="font-family:&quot;Segoe UI&quot;;>x</p>`,
      `<p style="font-family:&quot;Segoe UI&quot;;>x</p>`,
    ],
    [
      'UNTERMINATED_COMMENT',
      `<!-- <p style="font-family:&quot;Segoe UI&quot;;">x</p>`,
      `<!-- <p style="font-family:&quot;Segoe UI&quot;;">x</p>`,
    ],
    [
      'UNTERMINATED_MJ_STYLE',
      `<mj-style><p style="font-family:&quot;Segoe UI&quot;;">x</p>`,
      `<mj-style><p style="font-family:&quot;Segoe UI&quot;;">x</p>`,
    ],
    [
      'UNKNOWN_CHARACTER_REFERENCE',
      `<p style="content:&quot;Hello&NewLine;world&quot;;">x</p>`,
      `<p style="content:&quot;Hello&NewLine;world&quot;;">x</p>`,
    ],
    [
      'AMP_DOUBLE_ENCODED_WITH_QUOTES',
      `<p style="font-family:&quot;Segoe UI&quot;;content:'R&amp;amp;D';">x</p>`,
      `<p style="font-family:'Segoe UI';content:'R&amp;amp;D';">x</p>`,
    ],

    [
      'ENCODED_BACKSLASH',
      `<p style="content:&quot;Hello&#92;&quot;world&quot;;">x</p>`,
      `<p style="content:&quot;Hello&#92;&quot;world&quot;;">x</p>`,
    ],
    [
      'ENCODED_HEX_BACKSLASH',
      `<p style="content:&quot;Hello&#x5c;&quot;world&quot;;">x</p>`,
      `<p style="content:&quot;Hello&#x5c;&quot;world&quot;;">x</p>`,
    ],
    [
      'ESCAPED_CLOSING_QUOTE',
      String.raw`<p style="content:&quot;unfinished\&quot;;">x</p>`,
      String.raw`<p style="content:&quot;unfinished\&quot;;">x</p>`,
    ],
    [
      'UNESCAPED_NEWLINE',
      `<p style="content:&quot;Hello\nworld&quot;;">x</p>`,
      `<p style="content:&quot;Hello\nworld&quot;;">x</p>`,
    ],
    [
      'UNRELATED_LITERAL_CSS_STRING',
      `<p title="&quot;" style='content:"Hello";'>x</p>`,
      `<p title="&quot;" style='content:"Hello";'>x</p>`,
    ],
    [
      'ESCAPED_QUOTE_OUTSIDE_STRING',
      String.raw`<p style="--label:\&quot;word\&quot;; font-family:&quot;Segoe UI&quot;;">x</p>`,
      String.raw`<p style="--label:\&quot;word\&quot;; font-family:'Segoe UI';">x</p>`,
    ],
  ];

  const quoteCases = [
    ['LOWERCASE_NAMED_QUOTES', '&quot;', '&quot;'],
    ['UPPERCASE_NAMED_QUOTES', '&QUOT;', '&QUOT;'],
    ['MIXED_VALID_NAMED_QUOTES', '&quot;', '&QUOT;'],
    ['UPPERCASE_HEX', '&#X22;', '&#X22;'],
    ['PADDED_DECIMAL', '&#00034;', '&#00034;'],
    ['PADDED_HEX', '&#x00022;', '&#x00022;'],
    ['UPPERCASE_PADDED_HEX', '&#X0022;', '&#X0022;'],
    ['MIXED_QUOTE_REFERENCES', '&#034;', '&quot;'],
    ['MIXED_NUMERIC_REFERENCES', '&#X0022;', '&#00034;'],
  ].map(([name, open, close]) => [
    name,
    `font-family:${open}Segoe UI${close};`,
    "font-family:'Segoe UI';",
  ]);

  const cssCases = [
    [
      'COMMENT_BEFORE_STRING',
      '/* &quot; */ font-family:&quot;Segoe UI&quot;;',
      "/* &quot; */ font-family:'Segoe UI';",
    ],
    [
      'APOSTROPHE_IN_COMMENT',
      "/* ' */ font-family:&quot;Segoe UI&quot;;",
      "/* ' */ font-family:'Segoe UI';",
    ],
    [
      'MULTIPLE_COMMENTS',
      '/* one */ font-family:&quot;Segoe UI&quot;; /* two */ color:red;',
      "/* one */ font-family:'Segoe UI'; /* two */ color:red;",
    ],
    ['COMMENT_IN_STRING', 'content:&quot;/* not a comment */&quot;;', "content:'/* not a comment */';"],
    ['UNCLOSED_COMMENT_IN_STRING', 'content:&quot;/* text&quot;;', "content:'/* text';"],
    ['RAW_AMPERSAND_IN_CONVERTED_STRING', 'content:&quot;R&D&quot;;', "content:'R&D';"],
    ['RAW_WORD_AMPERSAND', 'content:&quot;Rock&Roll&quot;;', "content:'Rock&Roll';"],
    ['RAW_URL_AMPERSAND', 'content:&quot;?a=1&b=2&quot;;', "content:'?a=1&b=2';"],
    ['AMP_REFERENCE_IN_STRING', 'content:&quot;R&amp;D&quot;;', "content:'R&amp;D';"],
    ['UPPERCASE_AMP_REFERENCE_IN_STRING', 'content:&QUOT;R&AMP;D&QUOT;;', "content:'R&AMP;D';"],
  ];

  for (const [name, encoded, baseline] of [...quoteCases, ...cssCases]) {
    cases.push([name, `<p style="${encoded}">x</p>`, `<p style="${baseline}">x</p>`]);
  }

  for (const reference of [
    '&NewLine;', '&Tab;', '&sol;', '&ast;', '&unknown;', '&copy;',
    '&#10;', '&#x0a;', '&#92;', '&#x5c;', '&#00035;', '&#xZZ;',
    '&#34', '&#x22', '&#', '&quot', '&apos', '&amp',
    '&#34x;', '&#x22z;', '&quotword', '&aposword', '&ampword', '&quot=word',
    '&QuOt;', '&qUoT;', '&APOS;', '&Apos;', '&Amp;', '&aMP;',
    '&QuOt', '&QUOTword', '&AMPword',
  ]) {
    const input = `<p style="font-family:&quot;Segoe UI&quot;; content:'${reference}';">x</p>`;
    cases.push([`UNSAFE_OR_AMBIGUOUS_REFERENCE_${reference}`, input, input]);
  }

  for (const reference of ['&#42;', '&sol;', '&NewLine;']) {
    const input = `<p style="/* ${reference} */ font-family:&quot;Segoe UI&quot;;">x</p>`;
    cases.push([`UNSAFE_REFERENCE_IN_COMMENT_${reference}`, input, input]);
  }

  const numericContext = '<!-- <p style="content:&#34;comment&#34;;"> -->'
    + '<mj-style>p { content: "&#x22;"; }</mj-style>'
    + '<p title="&#34;" style="font-family:&#34;Segoe UI&#34;;">&#x22;</p>';
  cases.push([
    'NUMERIC_MARKUP_PRESERVATION',
    numericContext,
    numericContext.replace('font-family:&#34;Segoe UI&#34;;', "font-family:'Segoe UI';"),
  ]);

  const pseudoTag = '<p style="font-family:&#34;X&#34;;">x</p>';
  const normalizedTag = `<p style="font-family:'X';">x</p>`;
  const cdata = `<![CDATA[x > ${pseudoTag}]]>`;
  cases.push(
    [
      'CDATA_IN_MJ_RAW_SVG',
      `<mj-raw><svg><text>${cdata}</text></svg></mj-raw>`,
      `<mj-raw><svg><text>${cdata}</text></svg></mj-raw>`,
    ],
    [
      'CDATA_FOLLOWED_BY_REAL_STYLE_IN_MJ_RAW',
      `<mj-raw>${cdata}${pseudoTag}</mj-raw>`,
      `<mj-raw>${cdata}${normalizedTag}</mj-raw>`,
    ],
    [
      'UNTERMINATED_CDATA',
      `${pseudoTag}<![CDATA[x > ${pseudoTag}</mj-raw>${pseudoTag}`,
      `${normalizedTag}<![CDATA[x > ${pseudoTag}</mj-raw>${pseudoTag}`,
    ],
    [
      'CDATA_IN_HTML_COMMENT',
      `<!-- ${cdata} -->${pseudoTag}`,
      `<!-- ${cdata} -->${normalizedTag}`,
    ],
    [
      'UNTERMINATED_CDATA_IN_HTML_COMMENT',
      `<!-- <![CDATA[x > ${pseudoTag} -->${pseudoTag}`,
      `<!-- <![CDATA[x > ${pseudoTag} -->${normalizedTag}`,
    ],
    [
      'MULTIPLE_CDATA_SECTIONS',
      `<mj-raw>${cdata}<![CDATA[y > ${pseudoTag}]]>${pseudoTag}</mj-raw>`,
      `<mj-raw>${cdata}<![CDATA[y > ${pseudoTag}]]>${normalizedTag}</mj-raw>`,
    ],
    [
      'CDATA_FIRST_CLOSING_DELIMITER',
      `<![CDATA[x > <![CDATA[${pseudoTag}]]>${pseudoTag}]]>`,
      `<![CDATA[x > <![CDATA[${pseudoTag}]]>${normalizedTag}]]>`,
    ],
    [
      'EMPTY_CDATA',
      `<![CDATA[]]>${pseudoTag}`,
      `<![CDATA[]]>${normalizedTag}`,
    ],
    [
      'CDATA_OPENING_CASE_SENSITIVE',
      `<![cdata[x > ${pseudoTag}]]>`,
      `<![cdata[x > ${normalizedTag}]]>`,
    ],
    [
      'CDATA_IN_SINGLE_QUOTED_ATTRIBUTE',
      `<p data-note='<![CDATA[x > ]]>' style="font-family:&#34;X&#34;;">x</p>`,
      `<p data-note='<![CDATA[x > ]]>' style="font-family:'X';">x</p>`,
    ],
    [
      'UNTERMINATED_CDATA_IN_DOUBLE_QUOTED_ATTRIBUTE',
      `<p data-note="<![CDATA[x >" style="font-family:&#34;X&#34;;">x</p>`,
      `<p data-note="<![CDATA[x >" style="font-family:'X';">x</p>`,
    ],
  );

  for (const element of [
    'mj-style', 'style', 'script', 'xmp', 'iframe', 'noembed', 'noframes',
    'textarea', 'title', 'noscript',
  ]) {
    for (const wrapper of ['', 'mj-raw']) {
      const body = `<${element} data-note="a > b">'${pseudoTag}'</${element}>`;
      const input = wrapper ? `<${wrapper}>${body}${pseudoTag}</${wrapper}>` : body + pseudoTag;
      const expected = wrapper
        ? `<${wrapper}>${body}${normalizedTag}</${wrapper}>`
        : body + normalizedTag;
      cases.push([`RAW_TEXT_${element}_${wrapper || 'HTML'}`, input, expected]);
    }

    const unclosed = `<mj-raw><${element}>'${pseudoTag}'</mj-raw>${pseudoTag}`;
    cases.push([`UNCLOSED_RAW_TEXT_${element}`, unclosed, unclosed]);

    const wrongClose = `<${element}>${pseudoTag}</${element}-other>${pseudoTag}`;
    cases.push([`RAW_TEXT_CLOSE_NAME_BOUNDARY_${element}`, wrongClose, wrongClose]);

    const cdataBody = `<${element}><![CDATA[x > ${pseudoTag}</${element}>`;
    cases.push([`CDATA_IN_RAW_TEXT_${element}`, cdataBody + pseudoTag, cdataBody + normalizedTag]);
  }

  for (const [name, input, expected] of [
    [
      'UPPERCASE_RAW_TEXT',
      `<STYLE>${pseudoTag}</sTyLe >${pseudoTag}`,
      `<STYLE>${pseudoTag}</sTyLe >${normalizedTag}`,
    ],
    [
      'SELF_CLOSING_HTML_RAW_TEXT',
      `<style/>${pseudoTag}</style>${pseudoTag}`,
      `<style/>${pseudoTag}</style>${normalizedTag}`,
    ],
    [
      'SELF_CLOSING_MJ_STYLE',
      `<mj-style/>${pseudoTag}`,
      `<mj-style/>${normalizedTag}`,
    ],
    [
      'RAW_TEXT_CLOSING_TAG_ATTRIBUTES',
      `<script>${pseudoTag}</script data-note="a > b">${pseudoTag}`,
      `<script>${pseudoTag}</script data-note="a > b">${normalizedTag}`,
    ],
    [
      'RAW_TEXT_CLOSING_TAG_SLASH',
      `<textarea>${pseudoTag}</textarea/>${pseudoTag}`,
      `<textarea>${pseudoTag}</textarea/>${normalizedTag}`,
    ],
    [
      'MALFORMED_RAW_TEXT_CLOSING_TAG',
      `<style>${pseudoTag}</style data-note="unfinished>${pseudoTag}`,
      `<style>${pseudoTag}</style data-note="unfinished>${pseudoTag}`,
    ],
    [
      'RAW_TEXT_IN_HTML_COMMENT',
      `<!-- <style>${pseudoTag} -->${pseudoTag}`,
      `<!-- <style>${pseudoTag} -->${normalizedTag}`,
    ],
    [
      'RAW_TEXT_NAME_BOUNDARY',
      `<style-custom>${pseudoTag}</style-custom>`,
      `<style-custom>${normalizedTag}</style-custom>`,
    ],
    [
      'PLAINTEXT_UNTIL_END',
      `<plaintext>${pseudoTag}</plaintext>${pseudoTag}`,
      `<plaintext>${pseudoTag}</plaintext>${pseudoTag}`,
    ],
    [
      'REAL_STYLE_ON_RAW_TEXT_ELEMENT',
      `<textarea style="font-family:&#34;X&#34;;">${pseudoTag}</textarea>`,
      `<textarea style="font-family:'X';">${pseudoTag}</textarea>`,
    ],
  ]) {
    cases.push([name, input, expected]);
  }

  const urlCases = [
    ['URL_COMMENT_LIKE', 'background:url(https://example.test/a/*b);', 'background:url(https://example.test/a/*b);'],
    ['URL_ESCAPED_CLOSE', String.raw`background:URL( https://example.test/a\)/*b);`, String.raw`background:URL( https://example.test/a\)/*b);`],
    ['URL_QUOTED', 'background:url(&quot;https://example.test/a/*b&quot;);', "background:url('https://example.test/a/*b');"],
    ['URL_WITH_AMP', 'background:url(https://example.test/a/*b?q=R&amp;D);', 'background:url(https://example.test/a/*b?q=R&amp;D);'],
  ];
  for (const [name, encoded, baseline] of urlCases) {
    cases.push([
      name,
      `<p style="${encoded} font-family:&quot;X&quot;;">x</p>`,
      `<p style="${baseline} font-family:'X';">x</p>`,
    ]);
  }
  cases.push(
    ['UNCLOSED_URL', '<p style="background:url(a/*b; font-family:&quot;X&quot;;">x</p>', '<p style="background:url(a/*b; font-family:&quot;X&quot;;">x</p>'],
    ['SVG_SELF_CLOSING_TITLE', `<mj-raw><svg><title/></svg>${pseudoTag}</mj-raw>`, `<mj-raw><svg><title/></svg>${normalizedTag}</mj-raw>`],
    ['SVG_SELF_CLOSING_TITLE_ATTR', `<svg><title style="font-family:&#34;X&#34;;"/></svg>${pseudoTag}`, `<svg><title style="font-family:'X';"/></svg>${normalizedTag}`],
    ['NESTED_SVG_TITLE', `<svg><svg><title /></svg><title /></svg>${pseudoTag}`, `<svg><svg><title /></svg><title /></svg>${normalizedTag}`],
    ['HTML_TITLE_AFTER_SVG', `<svg/><title/>${pseudoTag}</title>${pseudoTag}`, `<svg/><title/>${pseudoTag}</title>${normalizedTag}`],
    ['HTML_TITLE_IN_FOREIGN_OBJECT', `<svg><foreignObject><title/>${pseudoTag}</title></foreignObject></svg>${pseudoTag}`, `<svg><foreignObject><title/>${pseudoTag}</title></foreignObject></svg>${normalizedTag}`],
    ['SVG_TITLE_UNQUOTED_SLASH', `<svg><title data-note=x/>${pseudoTag}</title></svg>${pseudoTag}`, `<svg><title data-note=x/>${pseudoTag}</title></svg>${normalizedTag}`],
    ['SVG_LITERAL_TITLE_CONTENT', `<svg><title>${pseudoTag}</title></svg>${pseudoTag}`, `<svg><title>${pseudoTag}</title></svg>${normalizedTag}`],
  );

  const apostropheCases = [];
  for (const apostrophe of ["'", '&apos;', '&#39;', '&#039;', '&#x27;', '&#X0027;']) {
    // A CSS backslash cannot escape an HTML delimiter: use an entity in single-quoted attributes.
    for (const delimiter of apostrophe === "'" ? ['"'] : ['"', "'"]) {
      cases.push([
        `APOSTROPHE_${apostrophe}_${delimiter}`,
        `<p style=${delimiter}font-family:&quot;Bob${apostrophe}s Font&quot;;${delimiter}>x</p>`,
        `<p style="font-family:'Bob\\${apostrophe}s Font';">x</p>`,
      ]);
      apostropheCases.push([
        `APOSTROPHE_${apostrophe}_${delimiter}`,
        `font-family:&quot;Bob${apostrophe}s Font&quot;;`,
        `font-family:'Bob\\${apostrophe}s Font';`,
        delimiter,
      ]);
    }
  }

  const escapeCases = [
    ['HEX_ESCAPE', String.raw`A\26 B`, String.raw`A\26 B`],
    ['SIX_DIGIT_ESCAPE', String.raw`A\000026B`, String.raw`A\000026B`],
    ['ESCAPED_BACKSLASH', String.raw`C:\\fonts`, String.raw`C:\\fonts`],
    [
      'ESCAPED_DOUBLE_QUOTE',
      String.raw`Say \&quot;Hello\&quot;`,
      String.raw`Say \&quot;Hello\&quot;`,
    ],
    ['ESCAPED_APOSTROPHE', String.raw`Bob\'s Font`, String.raw`Bob\'s Font`],
    ['ESCAPED_ENCODED_APOSTROPHE', String.raw`Bob\&#39;s Font`, String.raw`Bob\&#39;s Font`],
    ['EVEN_BACKSLASHES_BEFORE_APOSTROPHE', String.raw`Bob\\'s Font`, String.raw`Bob\\\'s Font`],
    ['TRAILING_BACKSLASH_PAIR', String.raw`path\\`, String.raw`path\\`],
    ['LINE_CONTINUATION', 'Hello\\\nworld', 'Hello\\\nworld'],
  ];

  for (const [name, encoded, baseline] of escapeCases) {
    cases.push([
      name,
      `<p style="content:&quot;${encoded}&quot;;">x</p>`,
      `<p style="content:'${baseline}';">x</p>`,
    ]);
  }

  for (const input of [null, undefined, 123, '', '<p style="color:red;">x</p>']) {
    assert.equal(normalize(input), input, 'non-encoded input');
  }

  for (const [name, input, expected] of cases) {
    assert.equal(normalize(input), expected, name);
    assert.equal(normalize(normalize(input)), expected, `${name} idempotence`);
    console.log(`${name}_GATE=PASS`);
  }

  if (process.argv.includes('--normalization-only')) {
    console.log('NORMALIZATION_CONTRACT_GATE=PASS');
    console.log('MJML_CONVERSION_GATE=SKIP (normalization-only mode)');
    console.log('DIFFERENTIAL_CSS_GATE=SKIP (normalization-only mode)');
    return;
  }

  global.window = global;
  const mjml2html = require('mjml-browser');

  const mjml = `<mjml>
    <mj-head><mj-style inline="inline">p { color: black; }</mj-style></mj-head>
    <mj-body><mj-section><mj-column><mj-text>
      <p style="font-family:&quot;Segoe UI&quot;, Arial;">x</p>
    </mj-text></mj-column></mj-section></mj-body>
  </mjml>`;

  const svgMjml = `<mjml><mj-body><mj-section><mj-column><mj-raw><svg><title/></svg></mj-raw><mj-text>${pseudoTag}</mj-text></mj-column></mj-section></mj-body></mjml>`;
  const svgConversion = mjml2html(normalize(svgMjml));
  const svgBaseline = mjml2html(svgMjml.replace(pseudoTag, normalizedTag));
  assert.equal(svgConversion.errors?.length || 0, 0);
  assert.equal(svgBaseline.errors?.length || 0, 0);
  assert.equal(svgConversion.html, svgBaseline.html);
  console.log('SVG_SELF_CLOSING_TITLE_CONVERSION_GATE=PASS');

  const result = mjml2html(normalize(mjml));
  assert.ok(result.html);
  assert.equal(result.errors?.length || 0, 0);
  assert.match(result.html, /Segoe UI/);

  const differentialCases = [
    ...codeRabbitCases.map(([name, ...declarations]) => [`CODERABBIT_${name}`, ...declarations]),
    ...urlCases.map(([name, encoded, baseline]) => [name, `${encoded} font-family:&quot;X&quot;;`, `${baseline} font-family:'X';`]),
    ...quoteCases,
    ...cssCases,
    ['FONT_FAMILY', 'font-family:&quot;Segoe UI&quot;, Arial;', "font-family:'Segoe UI', Arial;"],
    ['CONTENT', 'content:&quot;Hello&quot;;', "content:'Hello';"],
    [
      'FONT_VARIATION',
      'font-variation-settings:&quot;wght&quot; 400;',
      "font-variation-settings:'wght' 400;",
    ],
    ['CUSTOM_PROPERTY', '--custom-label:&quot;Hello&quot;;', "--custom-label:'Hello';"],
    ['APOSTROPHE', 'font-family:&quot;Bob&#39;s Font&quot;;', "font-family:'Bob\\&#39;s Font';"],
    ['NESTED_QUOTES', "content:'&quot;Hello&quot;';", "content:'&quot;Hello&quot;';"],
    ...apostropheCases,
    ...escapeCases.map(([name, encoded, baseline]) => [
      name,
      `content:&quot;${encoded}&quot;;`,
      `content:'${baseline}';`,
    ]),
  ];

  const convertedStyle = (declaration, applyNormalization, delimiter = '"') => {
    const input = `<mjml>
      <mj-head><mj-style inline="inline">p { color: black; }</mj-style></mj-head>
      <mj-body><mj-section><mj-column><mj-text>
        <p data-probe="target" style=${delimiter}${declaration}${delimiter}>Probe</p>
      </mj-text></mj-column></mj-section></mj-body>
    </mjml>`;

    const conversion = mjml2html(applyNormalization ? normalize(input) : input);

    assert.ok(conversion.html);
    assert.equal(conversion.errors?.length || 0, 0);

    const tag = conversion.html.match(/<p\b(?=[^>]*data-probe="target")[^>]*>/i)?.[0];
    assert.ok(tag, 'target paragraph must survive conversion');

    const style = tag.match(/\bstyle="([^"]+)"/i)?.[1];
    assert.ok(style, 'target style must survive conversion');
    return style;
  };

  for (const [name, encoded, baseline, delimiter] of differentialCases) {
    assert.equal(
      convertedStyle(encoded, true, delimiter),
      convertedStyle(baseline, false),
      `${name} CSS equivalence`
    );
    console.log(`${name}_DIFFERENTIAL_GATE=PASS`);
  }

  for (const [name] of codeRabbitCases) {
    console.log(`CODERABBIT_${name}_GATE=PASS`);
  }

  assert.equal(
    convertedStyle('font-family:&quot;Segoe UI&quot;, Arial;', true, "'"),
    convertedStyle("font-family:'Segoe UI', Arial;", false),
    'single-quoted HTML attribute CSS equivalence'
  );
  console.log('SINGLE_QUOTED_ATTRIBUTE_DIFFERENTIAL_GATE=PASS');

  console.log('DIFFERENTIAL_CSS_GATE=PASS');

  console.log('NORMALIZATION_CONTRACT_GATE=PASS');
  console.log('MJML_CONVERSION_GATE=PASS');
  console.log('LEGACY_REGRESSION_GATE=PASS');
}

main().catch((error) => {
  console.error(`${error.name}: ${error.message}`);
  process.exitCode = 1;
});
