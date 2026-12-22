// Lets a unit test (node --test) import the client's own modules: the «@/» alias, extensionless imports, tsx, type
// imports that are not marked as such, and scss, which becomes an empty class map. `stubs` replaces whole modules in the
// client's own imports, keyed by the specifier they are imported with, by the source of another one.
// Import it first, then import the client's modules with `await import('@/…')`.
import {existsSync, readFileSync} from 'node:fs';
import {registerHooks} from 'node:module';
import {fileURLToPath, pathToFileURL} from 'node:url';
import ts from 'typescript';

export const SRC = new URL('../', import.meta.url);
export const stubs = {};

const transpile = code => ts.transpileModule(code, {
	compilerOptions: {module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX},
}).outputText;

registerHooks({
	resolve(specifier, context, nextResolve) {
		if (context.parentURL?.startsWith(SRC.href) && Object.hasOwn(stubs, specifier)) {
			return {url: `stub:${specifier}`, shortCircuit: true};
		}
		const inClient = specifier.startsWith('@/')
			? new URL(specifier.slice(2), SRC)
			: specifier.startsWith('.') && context.parentURL?.startsWith(SRC.href) && new URL(specifier, context.parentURL);
		if (!inClient) {
			// A stub has no place of its own to look for node_modules from
			return nextResolve(specifier, context.parentURL?.startsWith('stub:') ? {...context, parentURL: import.meta.url} : context);
		}
		const path = fileURLToPath(inClient);
		const file = ['.ts', '.tsx', '/index.ts', '/index.tsx', ''].map(suffix => path + suffix).find(existsSync);
		return file ? {url: pathToFileURL(file).href, shortCircuit: true} : nextResolve(specifier, context);
	},
	load(url, context, nextLoad) {
		if (url.startsWith('stub:')) {
			return {format: 'module', source: stubs[url.slice('stub:'.length)], shortCircuit: true};
		}
		if (url.endsWith('.scss')) {
			return {format: 'module', source: 'export default {};', shortCircuit: true};
		}
		return url.startsWith(SRC.href) && /\.tsx?$/.test(url)
			? {format: 'module', source: transpile(readFileSync(new URL(url), 'utf8')), shortCircuit: true}
			: nextLoad(url, context);
	},
});
