import { defineConfig } from 'vite-plus';

export default defineConfig({
	run: {
		tasks: {
			'deploy': {
				cache: false,
				command: 'void deploy --dir dist --platform cloudflare',
				dependsOn: ['build'],
			},
			'deploy:preview': {
				cache: false,
				command: 'void deploy --dir dist --platform cloudflare --preview preview-$(printf %s "$WORKERS_CI_BRANCH" | sha1sum | cut -c1-12)',
				dependsOn: ['build'],
			},
		},
	},
});
