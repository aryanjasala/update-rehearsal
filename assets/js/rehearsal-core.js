/**
 * Update Rehearsal: pure helpers for comparing a page before and after an update.
 *
 * No WordPress or browser dependencies, so the same file runs on the rehearsal
 * screen (as window.updateRehearsalCore) and in Node unit tests (as a module).
 *
 * @param {Object}             root    The global object, when there is no module system.
 * @param {function(): Object} factory Builds the helpers.
 */
( function ( root, factory ) {
	if ( typeof module === 'object' && module.exports ) {
		module.exports = factory();
	} else {
		root.updateRehearsalCore = factory();
	}
// eslint-disable-next-line no-undef -- self is the browser's global object, and the typeof check keeps it from being read where it does not exist.
} )( typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	// Above this many line pairs the text diff falls back to comparing sets of lines.
	const MAX_DIFF_CELLS = 4000000;

	const ENTITIES = { '&nbsp;': ' ', '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#039;': "'", '&#39;': "'", '&#8211;': '-', '&#8212;': '-', '&#8217;': "'", '&#8220;': '"', '&#8221;': '"', '&hellip;': '...', '&#8230;': '...' };

	const BLOCK_TAGS = /<\/?(?:address|article|aside|blockquote|br|dd|div|dl|dt|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul|option|button|label)\b[^>]*>/gi;

	const LEVELS = {
		'PHP Fatal error': 'fatal',
		'PHP Parse error': 'fatal',
		'PHP Recoverable fatal error': 'fatal',
		'PHP Catchable fatal error': 'fatal',
		'PHP Warning': 'warning',
		'PHP Notice': 'notice',
		'PHP Strict Standards': 'notice',
		'PHP Deprecated': 'deprecated',
	};

	// How bad each level is, for sorting and for the verdict.
	const SEVERITY = { fatal: 3, warning: 2, database: 2, notice: 1, deprecated: 1 };

	/**
	 * Escapes text for use in a regular expression.
	 *
	 * @param {string} text Text.
	 * @return {string} Escaped.
	 */
	function escapeRegExp( text ) {
		return String( text ).replace( /[.*+?^${}()|[\]\\/]/g, '\\$&' );
	}

	/**
	 * Removes what changes on every request, so two copies of the same page compare equal.
	 *
	 * @param {string} html    Page HTML.
	 * @param {Object} options siteUrls: addresses of the copies, replaced with {site}. rules: regular expression sources removed.
	 * @return {string} Normalised HTML.
	 */
	function normaliseHtml( html, options ) {
		const opts = options || {};
		let out = String( html || '' );

		( opts.siteUrls || [] ).filter( Boolean ).forEach( function ( url ) {
			const plain = String( url ).replace( /\/+$/, '' );
			const escaped = plain.replace( /\//g, '\\/' );
			out = out.split( escaped ).join( '{site}' ).split( plain ).join( '{site}' ).split( encodeURIComponent( plain ) ).join( '{site}' );
		} );

		( opts.rules || [] ).forEach( function ( rule ) {
			let pattern;
			try {
				pattern = new RegExp( rule, 'gi' );
			} catch {
				return;
			}
			out = out.replace( pattern, '' );
		} );

		return out;
	}

	/**
	 * The text a visitor reads, one line per block.
	 *
	 * @param {string} html Page HTML.
	 * @return {string[]} Lines.
	 */
	function visibleText( html ) {
		return String( html || '' )
			.replace( /<head\b[\s\S]*?<\/head>/gi, ' ' )
			.replace( /<(script|style|noscript|template|svg)\b[\s\S]*?<\/\1>/gi, ' ' )
			.replace( /<!--[\s\S]*?-->/g, ' ' )
			.replace( BLOCK_TAGS, '\n' )
			.replace( /<[^>]+>/g, ' ' )
			.replace( /&(?:[a-z]+|#\d+);/gi, function ( entity ) {
				return Object.prototype.hasOwnProperty.call( ENTITIES, entity ) ? ENTITIES[ entity ] : ' ';
			} )
			.split( '\n' )
			.map( function ( line ) {
				return line.replace( /\s+/g, ' ' ).trim();
			} )
			.filter( Boolean );
	}

	/**
	 * Element signatures in the body (tag#id.classes) with how often each appears.
	 *
	 * @param {string} html Page HTML.
	 * @return {Object<string, number>} Signature => count.
	 */
	function elementSignatures( html ) {
		const body = String( html || '' )
			.replace( /<head\b[\s\S]*?<\/head>/gi, '' )
			.replace( /<(script|style|template)\b[\s\S]*?<\/\1>/gi, '' )
			.replace( /<!--[\s\S]*?-->/g, '' );
		const counts = {};
		const tag = /<([a-z][a-z0-9-]*)\b([^>]*)>/gi;
		let match;
		while ( ( match = tag.exec( body ) ) !== null ) {
			const name = match[ 1 ].toLowerCase();
			if ( name === 'html' || name === 'body' || name === 'br' || name === 'wbr' ) {
				continue;
			}
			const attrs = match[ 2 ];
			const id = ( attrs.match( /\sid\s*=\s*["']([^"']+)["']/i ) || [] )[ 1 ];
			const classes = ( ( attrs.match( /\sclass\s*=\s*["']([^"']*)["']/i ) || [] )[ 1 ] || '' )
				.split( /\s+/ )
				.filter( Boolean )
				.sort();
			const signature = name + ( id ? '#' + id : '' ) + ( classes.length ? '.' + classes.join( '.' ) : '' );
			counts[ signature ] = ( counts[ signature ] || 0 ) + 1;
		}
		return counts;
	}

	/**
	 * Lines added and removed between two lists, in order (longest common subsequence).
	 *
	 * @param {string[]} before Lines before.
	 * @param {string[]} after  Lines after.
	 * @return {{added: string[], removed: string[]}} Changes.
	 */
	function diffLines( before, after ) {
		const a = before || [];
		const b = after || [];

		// Skip what both share at the start and end.
		let start = 0;
		while ( start < a.length && start < b.length && a[ start ] === b[ start ] ) {
			start++;
		}
		let endA = a.length;
		let endB = b.length;
		while ( endA > start && endB > start && a[ endA - 1 ] === b[ endB - 1 ] ) {
			endA--;
			endB--;
		}
		const x = a.slice( start, endA );
		const y = b.slice( start, endB );

		if ( x.length * y.length > MAX_DIFF_CELLS ) {
			const inX = new Set( x );
			const inY = new Set( y );
			return {
				added: y.filter( ( line ) => ! inX.has( line ) ),
				removed: x.filter( ( line ) => ! inY.has( line ) ),
			};
		}

		const rows = x.length + 1;
		const cols = y.length + 1;
		const table = new Uint32Array( rows * cols );
		for ( let i = x.length - 1; i >= 0; i-- ) {
			for ( let j = y.length - 1; j >= 0; j-- ) {
				table[ i * cols + j ] = x[ i ] === y[ j ] ? table[ ( i + 1 ) * cols + j + 1 ] + 1 : Math.max( table[ ( i + 1 ) * cols + j ], table[ i * cols + j + 1 ] );
			}
		}

		const added = [];
		const removed = [];
		let i = 0;
		let j = 0;
		while ( i < x.length && j < y.length ) {
			if ( x[ i ] === y[ j ] ) {
				i++;
				j++;
			} else if ( table[ ( i + 1 ) * cols + j ] >= table[ i * cols + j + 1 ] ) {
				removed.push( x[ i++ ] );
			} else {
				added.push( y[ j++ ] );
			}
		}
		while ( i < x.length ) {
			removed.push( x[ i++ ] );
		}
		while ( j < y.length ) {
			added.push( y[ j++ ] );
		}
		return { added, removed };
	}

	/**
	 * What changed on a page: visible text and elements.
	 *
	 * @param {string} beforeHtml Page before, normalised.
	 * @param {string} afterHtml  Page after, normalised.
	 * @param {Object} options    maxText (default 20), maxElements (default 30).
	 * @return {{changed: boolean, text_added: string[], text_removed: string[], elements_added: string[], elements_removed: string[]}} Summary.
	 */
	function diffSummary( beforeHtml, afterHtml, options ) {
		const opts = options || {};
		const maxText = opts.maxText || 20;
		const maxElements = opts.maxElements || 30;
		const empty = { changed: false, text_added: [], text_removed: [], elements_added: [], elements_removed: [] };
		if ( beforeHtml === afterHtml ) {
			return empty;
		}

		const text = diffLines( visibleText( beforeHtml ), visibleText( afterHtml ) );
		const before = elementSignatures( beforeHtml );
		const after = elementSignatures( afterHtml );
		const added = [];
		const removed = [];
		Object.keys( Object.assign( {}, before, after ) )
			.sort()
			.forEach( function ( signature ) {
				const diff = ( after[ signature ] || 0 ) - ( before[ signature ] || 0 );
				if ( diff > 0 ) {
					added.push( diff > 1 ? signature + ' (' + diff + ')' : signature );
				} else if ( diff < 0 ) {
					removed.push( diff < -1 ? signature + ' (' + -diff + ')' : signature );
				}
			} );

		return {
			changed: text.added.length + text.removed.length + added.length + removed.length > 0,
			text_added: text.added.slice( 0, maxText ),
			text_removed: text.removed.slice( 0, maxText ),
			elements_added: added.slice( 0, maxElements ),
			elements_removed: removed.slice( 0, maxElements ),
		};
	}

	/**
	 * Splits a debug.log into entries. Lines without a timestamp (stack traces) belong to the entry before.
	 *
	 * @param {string} text debug.log contents.
	 * @return {Array<{level: string, message: string, file: string, line: number, trace: string[], raw: string}>} Entries.
	 */
	function parseDebugLog( text ) {
		const entries = [];
		String( text || '' )
			.split( /\r?\n/ )
			.forEach( function ( line ) {
				const stamped = line.match( /^\[[^\]]+\]\s?(.*)$/ );
				if ( stamped ) {
					entries.push( parseEntry( stamped[ 1 ] ) );
				} else if ( entries.length && line.trim() ) {
					const last = entries[ entries.length - 1 ];
					last.raw += '\n' + line;
					const frame = line.match( /^#\d+\s+(\/[^(:\s]+)/ );
					if ( frame ) {
						last.trace.push( frame[ 1 ] );
					}
				}
			} );
		return entries;
	}

	/**
	 * One log line without its timestamp.
	 *
	 * @param {string} line Line.
	 * @return {Object} Entry.
	 */
	function parseEntry( line ) {
		const entry = { level: 'log', message: line.trim(), file: '', line: 0, trace: [], raw: line };
		const typed = line.match( /^(PHP [A-Za-z ]+?):\s+([\s\S]*)$/ );
		if ( typed && LEVELS[ typed[ 1 ] ] ) {
			entry.level = LEVELS[ typed[ 1 ] ];
			entry.message = typed[ 2 ].trim();
		} else if ( /^WordPress database error/.test( line ) ) {
			entry.level = 'database';
		}

		const where = entry.message.match( /^([\s\S]*?) in (\/\S+?)(?: on line |:)(\d+)\s*$/ );
		if ( where ) {
			entry.message = where[ 1 ].trim();
			entry.file = where[ 2 ];
			entry.line = parseInt( where[ 3 ], 10 );
		}
		return entry;
	}

	/**
	 * Who an error belongs to: a plugin, theme, must-use plugin, drop-in or WordPress itself.
	 * An error inside WordPress goes to the first plugin or theme in its stack trace.
	 *
	 * @param {Object} entry    Parsed entry.
	 * @param {Object} manifest Bundle manifest with plugins and themes, for names.
	 * @return {{type: string, slug: string, name: string}} Source.
	 */
	function attribute( entry, manifest ) {
		const files = [ entry.file ].concat( entry.trace || [] ).filter( Boolean );
		if ( entry.level === 'database' ) {
			const caller = ( entry.message.match( /\/wp-content\/(?:plugins|themes|mu-plugins)\/[^\s,'")]+/ ) || [] )[ 0 ];
			if ( caller ) {
				files.unshift( caller );
			}
		}
		let found = null;
		for ( const file of files ) {
			found = sourceOf( file, manifest );
			if ( found.type !== 'core' && found.type !== 'other' ) {
				return found;
			}
		}
		return found || { type: 'other', slug: '', name: '' };
	}

	/**
	 * Source of one file path.
	 *
	 * @param {string} file     Path.
	 * @param {Object} manifest Manifest.
	 * @return {{type: string, slug: string, name: string}} Source.
	 */
	function sourceOf( file, manifest ) {
		const m = manifest || {};
		let match = file.match( /\/wp-content\/(plugins|themes|mu-plugins)\/([^/]+)/ );
		if ( match ) {
			const type = { plugins: 'plugin', themes: 'theme', 'mu-plugins': 'mu-plugin' }[ match[ 1 ] ];
			const slug = match[ 2 ];
			let name = slug;
			if ( type === 'plugin' ) {
				const plugin = ( m.plugins || [] ).find( ( item ) => item.slug === slug );
				name = plugin ? plugin.name : slug;
			} else if ( type === 'theme' ) {
				const theme = ( m.themes || [] ).find( ( item ) => item.slug === slug );
				name = theme ? theme.name : slug;
			}
			return { type, slug, name };
		}
		match = file.match( /\/wp-content\/([^/]+\.php)$/ );
		if ( match ) {
			return { type: 'drop-in', slug: match[ 1 ], name: match[ 1 ] };
		}
		if ( /\/(?:wp-includes|wp-admin)\/|\/wp-[a-z-]+\.php$|\/index\.php$|\/xmlrpc\.php$/.test( file ) ) {
			return { type: 'core', slug: 'wordpress', name: 'WordPress' };
		}
		return { type: 'other', slug: '', name: '' };
	}

	/**
	 * A key that stays the same for the same problem, whatever the line number.
	 *
	 * @param {Object} entry Entry with its source.
	 * @return {string} Key.
	 */
	function errorKey( entry ) {
		const message = String( entry.message || '' )
			.replace( /(\.php)(?::\d+| on line \d+)/g, '$1' )
			.replace( /\(\d+\)/g, '()' );
		const source = entry.source || {};
		return [ entry.level, source.type || '', source.slug || '', message ].join( '|' );
	}

	/**
	 * Whether an entry matches one of the ignore patterns: plain text found in
	 * the message or file, or a regular expression between slashes.
	 *
	 * @param {Object}   entry    Entry.
	 * @param {string[]} patterns Patterns.
	 * @return {boolean} Ignored.
	 */
	function isIgnored( entry, patterns ) {
		const haystack = entry.level + ': ' + entry.message + ' in ' + entry.file;
		return ( patterns || [] ).some( function ( pattern ) {
			const regex = String( pattern ).match( /^\/(.+)\/([a-z]*)$/ );
			if ( regex ) {
				try {
					return new RegExp( regex[ 1 ], regex[ 2 ] ).test( haystack );
				} catch {
					return false;
				}
			}
			return haystack.indexOf( pattern ) !== -1 || ( entry.raw || '' ).indexOf( pattern ) !== -1;
		} );
	}

	/**
	 * Parses a log, attributes each entry and drops plain log lines and ignored errors.
	 *
	 * @param {string}   text     debug.log contents.
	 * @param {Object}   manifest Manifest.
	 * @param {string[]} ignored  Ignore patterns.
	 * @return {Object[]} Errors with source and key.
	 */
	function errorsFromLog( text, manifest, ignored ) {
		return parseDebugLog( text )
			.filter( ( entry ) => entry.level !== 'log' && ! isIgnored( entry, ignored ) )
			.map( function ( entry ) {
				entry.source = attribute( entry, manifest );
				entry.key = errorKey( entry );
				return entry;
			} );
	}

	/**
	 * Errors after the update that were not there before.
	 *
	 * @param {Object[]} before Errors before.
	 * @param {Object[]} after  Errors after.
	 * @return {Object[]} New errors, one per key, with count.
	 */
	function newErrors( before, after ) {
		const seen = new Set( ( before || [] ).map( ( entry ) => entry.key ) );
		const grouped = {};
		( after || [] ).forEach( function ( entry ) {
			if ( seen.has( entry.key ) ) {
				return;
			}
			if ( ! grouped[ entry.key ] ) {
				grouped[ entry.key ] = Object.assign( {}, entry, { count: 0, fatal: entry.level === 'fatal' } );
			}
			grouped[ entry.key ].count++;
		} );
		return Object.keys( grouped )
			.map( ( key ) => grouped[ key ] )
			.sort( ( a, b ) => ( SEVERITY[ b.level ] || 0 ) - ( SEVERITY[ a.level ] || 0 ) );
	}

	/**
	 * Whether a response is an HTML page with nothing to read.
	 *
	 * @param {Object} side status, html.
	 * @return {boolean} Blank.
	 */
	function isBlank( side ) {
		return side.status === 200 && visibleText( side.html ).length === 0;
	}

	/**
	 * Compares one page before and after.
	 *
	 * @param {Object} url     path, label, admin, compare.
	 * @param {Object} before  status, ms, html, errors (attributed).
	 * @param {Object} after   status, ms, html, errors (attributed).
	 * @param {Object} options siteUrls, rules: for normaliseHtml. normalise: an extra function (html, phase) => html.
	 * @return {Object} Result with verdict and reasons.
	 */
	function compareUrl( url, before, after, options ) {
		const opts = options || {};
		const extra = typeof opts.normalise === 'function' ? opts.normalise : ( html ) => html;
		const fresh = newErrors( before.errors, after.errors );
		const reasons = [];
		// eslint-disable-next-line no-shadow -- this page's verdict, which raise() updates and the result returns as verdict.
		let verdict = 'green';
		const raise = ( level ) => {
			if ( level === 'red' || ( level === 'amber' && verdict === 'green' ) ) {
				verdict = level;
			}
		};

		fresh.forEach( function ( error ) {
			reasons.push( { code: error.fatal ? 'fatal' : error.level, path: url.path, source: error.source, message: error.message } );
			raise( error.fatal ? 'red' : 'amber' );
		} );

		if ( after.status >= 500 && before.status < 500 ) {
			reasons.push( { code: 'server_error', path: url.path, before: before.status, after: after.status } );
			raise( 'red' );
		} else if ( isBlank( after ) && ! isBlank( before ) && after.status === before.status ) {
			reasons.push( { code: 'blank', path: url.path } );
			raise( 'red' );
		} else if ( after.status !== before.status ) {
			reasons.push( { code: 'status', path: url.path, before: before.status, after: after.status } );
			raise( 'amber' );
		}

		let diff = { changed: false, text_added: [], text_removed: [], elements_added: [], elements_removed: [] };
		if ( url.compare !== false && after.status === before.status && after.status < 500 ) {
			diff = diffSummary( extra( normaliseHtml( before.html, opts ), 'before' ), extra( normaliseHtml( after.html, opts ), 'after' ) );
			if ( diff.changed ) {
				reasons.push( { code: 'visible', path: url.path } );
				raise( 'amber' );
			}
		}

		return {
			path: url.path,
			label: url.label,
			admin: !! url.admin,
			as: url.as || '',
			compare: url.compare !== false,
			verdict,
			errors: fresh.length,
			newErrors: fresh,
			reasons,
			diff,
			before: { status: before.status, ms: Math.round( before.ms || 0 ), bytes: ( before.html || '' ).length },
			after: { status: after.status, ms: Math.round( after.ms || 0 ), bytes: ( after.html || '' ).length },
		};
	}

	/**
	 * What the Changes column says about a page. A status that changed, or an
	 * error page, comes first: a page that went from 200 to 500 never reads
	 * "no changes", even though its HTML was not compared.
	 *
	 * @param {Object} url Page result: compare, before and after (status), diff.
	 * @return {{kind: string, before: number, after: number}} kind is broke, status, error, not_compared, changed or none.
	 */
	function changeSummary( url ) {
		const page = url || {};
		const before = Number( ( page.before && page.before.status ) || 0 );
		const after = Number( ( page.after && page.after.status ) || 0 );
		let kind = 'none';
		if ( before !== after ) {
			kind = after >= 500 || after === 0 ? 'broke' : 'status';
		} else if ( after >= 500 ) {
			kind = 'error';
		} else if ( page.compare === false ) {
			kind = 'not_compared';
		} else if ( page.diff && page.diff.changed ) {
			kind = 'changed';
		}
		return { kind, before, after };
	}

	/**
	 * Whether "Update for real" should ask first, and what to name.
	 *
	 * @param {string}   verdictName green, amber, red or failed.
	 * @param {string[]} reasons     The reasons in words.
	 * @return {{required: boolean, level: string, reasons: string[], more: number}} level is red or amber.
	 */
	function updateConfirm( verdictName, reasons ) {
		const list = ( reasons || [] ).filter( ( reason ) => typeof reason === 'string' && reason !== '' );
		const required = verdictName === 'red' || verdictName === 'amber';
		return { required, level: required ? verdictName : '', reasons: list.slice( 0, 5 ), more: Math.max( 0, list.length - 5 ) };
	}

	/**
	 * The headline of a report. A sample that found nothing is not the same as a safe update.
	 *
	 * @param {Object}      words   green, amber, red and sampleGreen.
	 * @param {string}      name    The verdict.
	 * @param {Object|null} sample  What the sample held, or null for a full copy.
	 * @return {string} The headline.
	 */
	function reportHeadline( words, name, sample ) {
		return sample && name === 'green' ? words.sampleGreen : words[ name ];
	}

	/**
	 * The overall verdict: the worst page decides.
	 *
	 * @param {Object[]} results Page results.
	 * @return {string} green, amber or red.
	 */
	function verdict( results ) {
		const order = { green: 0, amber: 1, red: 2 };
		return ( results || [] ).reduce( ( worst, result ) => ( order[ result.verdict ] > order[ worst ] ? result.verdict : worst ), 'green' );
	}

	/**
	 * New errors across all pages, grouped by problem, with the pages they showed on.
	 *
	 * @param {Object[]} results Page results.
	 * @return {Object[]} Errors.
	 */
	function collectErrors( results ) {
		const grouped = {};
		( results || [] ).forEach( function ( result ) {
			( result.newErrors || [] ).forEach( function ( error ) {
				if ( ! grouped[ error.key ] ) {
					grouped[ error.key ] = { level: error.level, message: error.message, file: error.file, line: error.line, fatal: !! error.fatal, count: 0, source: error.source, urls: [] };
				}
				grouped[ error.key ].count += error.count || 1;
				if ( grouped[ error.key ].urls.indexOf( result.path ) === -1 ) {
					grouped[ error.key ].urls.push( result.path );
				}
			} );
		} );
		return Object.keys( grouped )
			.map( ( key ) => grouped[ key ] )
			.sort( ( a, b ) => ( SEVERITY[ b.level ] || 0 ) - ( SEVERITY[ a.level ] || 0 ) );
	}

	/**
	 * The reasons for the verdict across all pages, one per problem, with the pages it showed on.
	 *
	 * @param {Object[]} results Page results.
	 * @return {Object[]} Reasons: code, paths, and source and message (errors) or before and after (statuses). Worst first.
	 */
	function summariseReasons( results ) {
		const order = { fatal: 0, server_error: 1, blank: 2, warning: 3, database: 3, notice: 4, deprecated: 5, status: 6, visible: 7 };
		const reasons = collectErrors( results ).map( ( error ) => ( { code: error.fatal ? 'fatal' : error.level, source: error.source, message: error.message, paths: error.urls } ) );
		const grouped = {};
		( results || [] ).forEach( function ( result ) {
			( result.reasons || [] ).forEach( function ( reason ) {
				if ( [ 'server_error', 'blank', 'status', 'visible' ].indexOf( reason.code ) === -1 ) {
					return;
				}
				const id = [ reason.code, reason.before, reason.after ].join( '|' );
				if ( ! grouped[ id ] ) {
					grouped[ id ] = { code: reason.code, before: reason.before, after: reason.after, paths: [] };
					reasons.push( grouped[ id ] );
				}
				grouped[ id ].paths.push( reason.path );
			} );
		} );
		return reasons.sort( ( a, b ) => ( order[ a.code ] === undefined ? 9 : order[ a.code ] ) - ( order[ b.code ] === undefined ? 9 : order[ b.code ] ) );
	}

	/**
	 * A short list of paths: the first few, then how many more.
	 *
	 * @param {string[]} paths Paths.
	 * @param {number}   max   How many to name.
	 * @return {{named: string[], more: number}} Named paths and the rest.
	 */
	function shortList( paths, max ) {
		const list = paths || [];
		const limit = max || 3;
		return { named: list.slice( 0, limit ), more: Math.max( 0, list.length - limit ) };
	}

	/**
	 * New errors counted per plugin or theme.
	 *
	 * @param {Object[]} errors Errors from collectErrors.
	 * @return {Object[]} Sources with fatal, warning, notice and deprecated counts, worst first.
	 */
	function summariseSources( errors ) {
		const sources = {};
		( errors || [] ).forEach( function ( error ) {
			const source = error.source || { type: 'other', slug: '', name: '' };
			const id = source.type + ':' + source.slug;
			if ( ! sources[ id ] ) {
				sources[ id ] = { type: source.type, slug: source.slug, name: source.name, fatal: 0, warning: 0, notice: 0, deprecated: 0 };
			}
			const level = error.fatal ? 'fatal' : { database: 'warning' }[ error.level ] || error.level;
			if ( Object.prototype.hasOwnProperty.call( sources[ id ], level ) ) {
				sources[ id ][ level ] += error.count || 1;
			}
		} );
		return Object.keys( sources )
			.map( ( id ) => sources[ id ] )
			.sort( ( a, b ) => b.fatal - a.fatal || b.warning - a.warning || b.notice + b.deprecated - ( a.notice + a.deprecated ) );
	}

	/**
	 * Puts a page's HTML in a frame safely: no scripts, assets from the live site.
	 *
	 * @param {string} html    Page HTML from the copy.
	 * @param {string} copyUrl Address of the copy.
	 * @param {string} liveUrl Address of the live site.
	 * @return {string} HTML for a sandboxed srcdoc frame.
	 */
	function previewHtml( html, copyUrl, liveUrl ) {
		const live = String( liveUrl || '' ).replace( /\/+$/, '' );
		let out = String( html || '' ).replace( /<script\b[\s\S]*?<\/script>/gi, '' );
		if ( copyUrl ) {
			const copy = String( copyUrl ).replace( /\/+$/, '' );
			out = out.split( copy.replace( /\//g, '\\/' ) ).join( live.replace( /\//g, '\\/' ) ).split( copy ).join( live );
		}
		const base = '<base href="' + live.replace( /"/g, '&quot;' ) + '/">';
		return /<head\b[^>]*>/i.test( out ) ? out.replace( /<head\b[^>]*>/i, ( head ) => head + base ) : base + out;
	}

	/**
	 * Text of a piece of HTML, with tags and entities gone.
	 *
	 * @param {string} html HTML.
	 * @return {string} Text on one line.
	 */
	function plainText( html ) {
		let text = String( html || '' ).replace( /<span\b[^>]*screen-reader-text[^>]*>[\s\S]*?<\/span>/gi, ' ' ).replace( /<[^>]*>/g, ' ' );
		Object.keys( ENTITIES ).forEach( ( entity ) => {
			text = text.split( entity ).join( ENTITIES[ entity ] );
		} );
		return text.replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * The screens in a wp-admin menu, read from the HTML of any admin page.
	 *
	 * @param {string} html Admin page HTML.
	 * @return {{key: string, label: string}[]} One entry per link: the page it opens, and its name.
	 */
	function adminMenu( html ) {
		const source = String( html || '' );
		const start = source.indexOf( 'id="adminmenu"' );
		if ( start === -1 ) {
			return [];
		}
		const stop = source.indexOf( 'id="collapse-menu"', start );
		const block = source.slice( start, stop === -1 ? undefined : stop );
		const seen = new Set();
		const items = [];
		block.replace( /<a\b[^>]*\bhref=["']([^"']*)["'][^>]*>([\s\S]*?)<\/a>/gi, ( match, href, inner ) => {
			const key = href.replace( /&#038;|&amp;/g, '&' ).replace( /^https?:\/\/[^/]+/i, '' ).replace( /^.*?\/wp-admin\//, '' );
			const label = plainText( inner.replace( /<span\b[^>]*(?:update-plugins|awaiting-mod|update-count|plugin-count)[^>]*>[\s\S]*?<\/span>(?:\s*<\/span>)?/gi, ' ' ) );
			if ( key && key !== '#' && label && ! seen.has( key ) ) {
				seen.add( key );
				items.push( { key, label } );
			}
			return match;
		} );
		return items;
	}

	/**
	 * Scripts and stylesheets a page loads, without their version numbers.
	 *
	 * @param {string} html Page HTML.
	 * @return {{url: string, type: string}[]} Files, once each.
	 */
	function assetsOf( html ) {
		const source = String( html || '' );
		const seen = new Set();
		const files = [];
		const add = ( url, type ) => {
			const clean = String( url ).replace( /&#038;|&amp;/g, '&' ).replace( /#.*$/, '' ).replace( /([?&])(?:ver|v)=[^&]*&?/, '$1' ).replace( /[?&]$/, '' );
			if ( clean && ! seen.has( clean ) ) {
				seen.add( clean );
				files.push( { url: clean, type } );
			}
		};
		source.replace( /<script\b[^>]*\bsrc=["']([^"']+)["']/gi, ( match, url ) => {
			add( url, 'script' );
			return match;
		} );
		source.replace( /<link\b[^>]*>/gi, ( tag ) => {
			if ( /\brel=["'][^"']*stylesheet/i.test( tag ) ) {
				const href = ( tag.match( /\bhref=["']([^"']+)["']/i ) || [] )[ 1 ];
				if ( href ) {
					add( href, 'style' );
				}
			}
			return tag;
		} );
		return files;
	}

	/**
	 * Files a page loads after a change that it did not load before.
	 *
	 * @param {string} beforeHtml Page before.
	 * @param {string} afterHtml  Page after.
	 * @return {{url: string, type: string}[]} New files.
	 */
	function assetsAdded( beforeHtml, afterHtml ) {
		const before = new Set( assetsOf( beforeHtml ).map( ( file ) => file.url ) );
		return assetsOf( afterHtml ).filter( ( file ) => ! before.has( file.url ) );
	}

	/**
	 * What adding a plugin added in the copy.
	 *
	 * @param {Object}   before  Reading before: tables, options, autoload_bytes, cron.
	 * @param {Object}   after   Reading after.
	 * @param {string[]} menuNew Admin screens the plugin added.
	 * @param {Object[]} assets  Front-end files: url, type, bytes, pages.
	 * @return {Object} The "added" part of a report.
	 */
	function addedReport( before, after, menuNew, assets ) {
		const had = ( list ) => new Set( list || [] );
		const tables = had( before.tables );
		const cron = had( before.cron );
		return {
			tables: ( after.tables || [] ).filter( ( name ) => ! tables.has( name ) ),
			options: Math.max( 0, ( after.options || 0 ) - ( before.options || 0 ) ),
			autoload_bytes: Math.max( 0, ( after.autoload_bytes || 0 ) - ( before.autoload_bytes || 0 ) ),
			cron: ( after.cron || [] ).filter( ( hook ) => ! cron.has( hook ) ),
			menu: menuNew || [],
			assets: assets || [],
		};
	}

	/**
	 * What removing a plugin left behind in the copy.
	 *
	 * @param {Object}   after    Reading after, with orphans: shortcodes and blocks left in page content.
	 * @param {string[]} menuGone Admin screens that went missing.
	 * @return {Object} The "removed" part of a report.
	 */
	function removedReport( after, menuGone ) {
		const orphans = ( after && after.orphans ) || {};
		const list = ( items ) => ( items || [] ).map( ( item ) => ( { name: item.name, pages: item.paths || item.pages || [] } ) );
		return { shortcodes: list( orphans.shortcodes ), blocks: list( orphans.blocks ), menu: menuGone || [] };
	}

	/**
	 * Reasons an add or a remove is not green: shortcodes and blocks left without
	 * their plugin on the pages checked, and admin screens that went missing.
	 *
	 * @param {Object} removed From removedReport().
	 * @return {Object[]} Reasons: code, name, paths.
	 */
	function removalReasons( removed ) {
		const out = [];
		( ( removed && removed.shortcodes ) || [] ).forEach( ( item ) => out.push( { code: 'orphan_shortcode', name: item.name, paths: item.pages } ) );
		( ( removed && removed.blocks ) || [] ).forEach( ( item ) => out.push( { code: 'orphan_block', name: item.name, paths: item.pages } ) );
		( ( removed && removed.menu ) || [] ).forEach( ( name ) => out.push( { code: 'missing_screen', name, paths: [] } ) );
		return out;
	}

	/**
	 * The verdict once reasons from an add or a remove are counted: they make a
	 * green rehearsal amber, and never lower a worse one.
	 *
	 * @param {string}   current green, amber or red.
	 * @param {Object[]} reasons From removalReasons().
	 * @return {string} Verdict.
	 */
	function withRemovalReasons( current, reasons ) {
		return current === 'green' && ( reasons || [] ).length ? 'amber' : current;
	}

	// ---------------------------------------------------------------------
	// Restoring a backup.
	// ---------------------------------------------------------------------

	/**
	 * The result of one page of a restored backup. There is nothing to compare
	 * with, so the page is judged against one that opens cleanly.
	 *
	 * @param {Object} url   path, label, admin.
	 * @param {Object} after status, ms, html, errors (attributed).
	 * @return {Object} Result with verdict and reasons.
	 */
	function restorePage( url, after ) {
		const result = compareUrl( Object.assign( {}, url, { compare: false } ), { status: 200, html: 'ok', errors: [] }, after, {} );
		result.reasons = result.reasons.map( ( reason ) => {
			const code = { server_error: 'restore_status', status: 'restore_status', blank: 'restore_blank' }[ reason.code ];
			return code ? Object.assign( {}, reason, { code } ) : reason;
		} );
		return result;
	}

	/**
	 * What is wrong with a restored backup apart from its pages: code the
	 * database expects and the backup lacks, and tables that did not load.
	 *
	 * @param {Object}   manifest     missing, site.table_prefix.
	 * @param {Object[]} tablesFailed table, error.
	 * @return {{verdict: string, reasons: Object[]}} Verdict and reasons.
	 */
	function restoreProblems( manifest, tablesFailed ) {
		const prefix = ( manifest.site && manifest.site.table_prefix ) || '';
		const core = [ 'posts', 'postmeta', 'options', 'users', 'usermeta', 'terms', 'term_taxonomy', 'term_relationships' ].map( ( table ) => prefix + table );
		const reasons = ( manifest.missing || [] ).map( ( item ) => ( { code: 'restore_missing_' + item.type, name: item.name } ) );
		let verdictName = reasons.length ? 'red' : 'green';
		( tablesFailed || [] ).forEach( ( failed ) => {
			reasons.push( { code: 'restore_table', name: failed.table, message: failed.error } );
			verdictName = core.indexOf( failed.table ) !== -1 || verdictName === 'red' ? 'red' : 'amber';
		} );
		return { verdict: verdictName, reasons };
	}

	// ---------------------------------------------------------------------
	// Rules from Axle Smoke Test, and checkout and form checks.
	// ---------------------------------------------------------------------

	const TAGS = [ 'a', 'article', 'aside', 'button', 'footer', 'form', 'h1', 'h2', 'h3', 'header', 'img', 'input', 'main', 'nav', 'section', 'select', 'table', 'textarea', 'ul' ];

	/**
	 * Whether a Smoke Test rule is a CSS selector and not text. Same reading as
	 * Smoke Test: starts with ".", "#" or "[", is a plain HTML tag name, or
	 * starts with "css:". "text:" forces text.
	 *
	 * @param {string} rule Rule.
	 * @return {boolean} True for a selector.
	 */
	function isSelectorRule( rule ) {
		const text = String( rule || '' ).trim();
		if ( /^text:/i.test( text ) ) {
			return false;
		}
		return /^(?:css:|[.#[])/i.test( text ) || TAGS.indexOf( text.toLowerCase() ) !== -1;
	}

	/**
	 * Which rules a page breaks.
	 *
	 * @param {string}   html     Page HTML.
	 * @param {Object}   rules    must and must_not: lists of text or selectors.
	 * @param {Function} selector Optional (html, selector) => boolean | null. null when it cannot be read.
	 * @return {string[]} Problems, such as: The page must contain "Add to cart", but it does not.
	 */
	function ruleFindings( html, rules, selector ) {
		const out = [];
		const text = visibleText( html ).join( '\n' ).toLowerCase();
		[ 'must', 'must_not' ].forEach( function ( kind ) {
			( ( rules && rules[ kind ] ) || [] ).forEach( function ( rule ) {
				const raw = String( rule );
				const plain = raw.replace( /^(?:text:|css:)/i, '' ).trim();
				let found;
				if ( isSelectorRule( raw ) ) {
					found = typeof selector === 'function' ? selector( html, plain ) : null;
					if ( found === null || found === undefined ) {
						return;
					}
				} else {
					found = plain !== '' && text.indexOf( plain.toLowerCase() ) !== -1;
				}
				if ( kind === 'must' && ! found ) {
					out.push( 'The page must contain "' + plain + '", but it does not.' );
				} else if ( kind === 'must_not' && found ) {
					out.push( 'The page must not contain "' + plain + '", but it does.' );
				}
			} );
		} );
		return out;
	}

	/**
	 * Rule problems that are new after the change.
	 *
	 * @param {string[]} before Problems before.
	 * @param {string[]} after  Problems after.
	 * @return {string[]} The new ones.
	 */
	function newRuleFindings( before, after ) {
		return ( after || [] ).filter( ( finding ) => ( before || [] ).indexOf( finding ) === -1 );
	}

	/**
	 * Compares a check before and after the change.
	 *
	 * Steps carry id, label, state (ok, failed or skipped) and message. A step
	 * that works before and fails after is a break. One that fails both times
	 * was never working, which is worth a look but not blamed on the change.
	 *
	 * @param {Object[]} before Steps before.
	 * @param {Object[]} after  Steps after.
	 * @return {{result: string, step: string, message: string}} result: ok, broke, failed_both or skipped.
	 */
	function judgeCheck( before, after ) {
		const was = {};
		( before || [] ).forEach( function ( step ) {
			was[ step.id ] = step;
		} );
		const failedBoth = [];
		let broke = null;
		( after || [] ).forEach( function ( step ) {
			if ( step.state !== 'failed' ) {
				return;
			}
			const earlier = was[ step.id ];
			if ( earlier && earlier.state === 'failed' ) {
				failedBoth.push( step );
			} else if ( ! broke ) {
				broke = step;
			}
		} );
		if ( broke ) {
			return { result: 'broke', step: broke.label, message: broke.message || '' };
		}
		if ( failedBoth.length ) {
			return { result: 'failed_both', step: failedBoth[ 0 ].label, message: failedBoth[ 0 ].message || '' };
		}
		const worked = ( after || [] ).some( ( step ) => step.state === 'ok' );
		return { result: worked ? 'ok' : 'skipped', step: '', message: '' };
	}

	/**
	 * Reasons from the checkout and form checks.
	 *
	 * @param {Object[]} checks Checks with name, result, step and message.
	 * @return {Object[]} Reasons: code (check_broke or check_failed_both), name, step, message.
	 */
	function checkReasons( checks ) {
		const out = [];
		( checks || [] ).forEach( function ( check ) {
			if ( check.result === 'broke' ) {
				out.push( { code: 'check_broke', name: check.name, step: check.step, message: check.message } );
			} else if ( check.result === 'failed_both' ) {
				out.push( { code: 'check_failed_both', name: check.name, step: check.step, message: check.message } );
			}
		} );
		return out;
	}

	/**
	 * The verdict once check reasons are counted: a break is red, a check that
	 * never worked makes a green rehearsal amber.
	 *
	 * @param {string}   current Verdict so far.
	 * @param {Object[]} reasons From checkReasons().
	 * @return {string} Verdict.
	 */
	function withCheckReasons( current, reasons ) {
		if ( ( reasons || [] ).some( ( reason ) => reason.code === 'check_broke' ) ) {
			return 'red';
		}
		return current === 'green' && ( reasons || [] ).length ? 'amber' : current;
	}

	/**
	 * The size of a file the copy served, from the response.
	 *
	 * @param {Object} response Response: bytes (Uint8Array) or text.
	 * @return {number} Bytes.
	 */
	function responseBytes( response ) {
		if ( response && response.bytes && typeof response.bytes.length === 'number' ) {
			return response.bytes.length;
		}
		return response && typeof response.text === 'string' ? response.text.length : 0;
	}

	/**
	 * Which login a page needs: a role, or none for a visitor.
	 *
	 * @param {Object} url Page entry: as (role) and admin.
	 * @return {string} Role, or an empty string for a visitor.
	 */
	function loginOf( url ) {
		if ( url && typeof url.as === 'string' ) {
			return url.as === 'visitor' ? '' : url.as;
		}
		return url && url.admin ? 'administrator' : '';
	}

	/**
	 * Orders pages so each login happens once: visitors, then administrators, then other roles.
	 *
	 * @param {Object[]} urls Pages.
	 * @return {Object[]} Sorted copy.
	 */
	function groupByLogin( urls ) {
		const rank = ( url ) => {
			const login = loginOf( url );
			// eslint-disable-next-line no-nested-ternary -- visitors, then administrators, then other roles, kept as written.
			return login === '' ? 0 : login === 'administrator' ? 1 : 2;
		};
		return ( urls || [] )
			.map( ( url, index ) => ( { url, index } ) )
			.sort( ( a, b ) => rank( a.url ) - rank( b.url ) || loginOf( a.url ).localeCompare( loginOf( b.url ) ) || a.index - b.index )
			.map( ( item ) => item.url );
	}

	/**
	 * Bytes in words.
	 *
	 * @param {number} bytes Bytes.
	 * @return {string} Size.
	 */
	function formatBytes( bytes ) {
		const units = [ 'B', 'KB', 'MB', 'GB' ];
		let value = Number( bytes ) || 0;
		let unit = 0;
		while ( value >= 1024 && unit < units.length - 1 ) {
			value /= 1024;
			unit++;
		}
		return ( unit ? value.toFixed( 1 ) : String( value ) ) + ' ' + units[ unit ];
	}

	/**
	 * Finds which updates break the copy by trying halves of the set.
	 *
	 * The whole set is known to fail. Each probe applies a subset to a fresh copy.
	 * When neither half fails alone, the two halves interact and are reported
	 * together. After a culprit is found the rest is tried once: if it is fine it
	 * is safe to update, if not the search goes on in the rest.
	 *
	 * @param {string[]}                             keys    Update keys that fail together.
	 * @param {function(string[]): Promise<boolean>} fails   Whether a subset breaks the copy.
	 * @param {number}                               maxRuns Most probes to spend.
	 * @return {Promise<{culprits: string[][], safe: string[], interaction: boolean, gaveUp: boolean, runs: number, steps: Object[]}>} Result.
	 */
	async function bisect( keys, fails, maxRuns ) {
		const steps = [];
		const culprits = [];
		let runs = 0;
		let gaveUp = false;
		let interaction = false;
		let safe = [];
		let rest = keys.slice();
		const probe = async ( subset ) => {
			runs++;
			const failing = await fails( subset.slice() );
			steps.push( { keys: subset.slice(), failing: !! failing } );
			return !! failing;
		};

		while ( rest.length ) {
			let set = rest.slice();
			while ( set.length > 1 ) {
				const half = Math.ceil( set.length / 2 );
				const first = set.slice( 0, half );
				const second = set.slice( half );
				if ( runs >= maxRuns ) {
					gaveUp = true;
					break;
				}
				if ( await probe( first ) ) {
					set = first;
					continue;
				}
				if ( runs >= maxRuns ) {
					gaveUp = true;
					break;
				}
				if ( await probe( second ) ) {
					set = second;
					continue;
				}
				interaction = true;
				break;
			}
			culprits.push( set );
			rest = rest.filter( ( key ) => set.indexOf( key ) === -1 );
			if ( gaveUp || interaction || ! rest.length ) {
				break;
			}
			if ( runs >= maxRuns ) {
				gaveUp = true;
				break;
			}
			if ( ! ( await probe( rest ) ) ) {
				safe = rest;
				break;
			}
		}

		return { culprits, safe, interaction, gaveUp, runs, steps };
	}

	return {
		bisect,
		escapeRegExp,
		normaliseHtml,
		visibleText,
		elementSignatures,
		diffLines,
		diffSummary,
		parseDebugLog,
		attribute,
		sourceOf,
		errorKey,
		isIgnored,
		errorsFromLog,
		newErrors,
		isBlank,
		compareUrl,
		restorePage,
		restoreProblems,
		changeSummary,
		updateConfirm,
		reportHeadline,
		verdict,
		collectErrors,
		summariseSources,
		summariseReasons,
		shortList,
		previewHtml,
		formatBytes,
		plainText,
		adminMenu,
		assetsOf,
		assetsAdded,
		addedReport,
		removedReport,
		removalReasons,
		withRemovalReasons,
		isSelectorRule,
		ruleFindings,
		newRuleFindings,
		judgeCheck,
		checkReasons,
		withCheckReasons,
		responseBytes,
		loginOf,
		groupByLogin,
	};
} );
