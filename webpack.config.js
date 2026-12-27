import Encore from '@symfony/webpack-encore';
import path from 'path';

// Manually configure the runtime environment if not already configured yet by the "encore" command.
// It's useful when you use tools that rely on webpack.config.js file.
if (!Encore.isRuntimeEnvironmentConfigured()) {
    Encore.configureRuntimeEnvironment(process.env.NODE_ENV || 'dev');
}

Encore
    .addAliases({
        '@foliate': path.resolve(import.meta.dirname, 'assets/vendor/foliate-js'),
        '@App': path.resolve(import.meta.dirname, 'assets/'),
        '@CoreBundle': path.resolve(import.meta.dirname, 'src/CoreBundle/assets/'),
        '@GamesBundle': path.resolve(import.meta.dirname, 'src/GamesBundle/assets/'),
        '@AnimeBundle': path.resolve(import.meta.dirname, 'src/AnimeBundle/assets/'),
        '@BooksBundle': path.resolve(import.meta.dirname, 'src/BooksBundle/assets/'),
        '@MangaBundle': path.resolve(import.meta.dirname, 'src/MangaBundle/assets/'),
        '@HoyoverseBundle': path.resolve(import.meta.dirname, 'src/HoyoverseBundle/assets/'),
        '@GryphlineBundle': path.resolve(import.meta.dirname, 'src/GryphlineBundle/assets/'),
        '@PerfectworldBundle': path.resolve(import.meta.dirname, 'src/PerfectworldBundle/assets/'),
        '@ElementagamesBundle': path.resolve(import.meta.dirname, 'src/ElementagamesBundle/assets/'),
        '@KurogamesBundle': path.resolve(import.meta.dirname, 'src/KurogamesBundle/assets/'),
        '@VideosBundle': path.resolve(import.meta.dirname, 'src/VideosBundle/assets/'),
        // The Hunspell files of the EPUB editor's spell check: the package exports only its Node loader (index.js)
        '@dictionary-en': path.resolve(import.meta.dirname, 'node_modules/dictionary-en/'),
    })
    // directory where compiled assets will be stored
    .setOutputPath('public/build/')
    // public path used by the web server to access the output path
    .setPublicPath('/build')
    // only needed for CDN's or subdirectory deploy
    //.setManifestKeyPrefix('build/')

    .copyFiles([
        {from: path.resolve(import.meta.dirname, 'src/AnimeBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/BooksBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/MangaBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/CoreBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/GamesBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/HoyoverseBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/GryphlineBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
        {from: path.resolve(import.meta.dirname, 'src/VideosBundle/assets/images/'), to: 'images/[path][name].[hash:8].[ext]', pattern: /\.(png|jpg|jpeg|svg|ico)$/},
    ])

    /*
     * ENTRY CONFIG
     *
     * Each entry will result in one JavaScript file (e.g. app.js)
     * and one CSS file (e.g. app.css) if your JavaScript imports CSS.
     */
    .addEntry('core', '@CoreBundle/app.js')
    .addEntry('admin', '@CoreBundle/admin.js')
    .addEntry('login', '@CoreBundle/login.js')
    .addEntry('anime', '@AnimeBundle/app.js')
    .addEntry('books', '@BooksBundle/app.js')
    .addEntry('manga', '@MangaBundle/app.js')
    .addEntry('games', '@GamesBundle/app.js')
    .addEntry('videos', '@VideosBundle/app.js')
    .addEntry('app', '@App/app.js')

    // When enabled, Webpack "splits" your files into smaller pieces for greater optimization.
    .splitEntryChunks()

    // enables the Symfony UX Stimulus bridge (used in assets/stimulus_bootstrap.js)
    // .enableStimulusBridge('./assets/controllers.json')

    // will require an extra script tag for runtime.js
    // but, you probably want this, unless you're building a single-page app
    .enableSingleRuntimeChunk()

    /*
     * FEATURE CONFIG
     *
     * Enable & configure other features below. For a full
     * list of features, see:
     * https://symfony.com/doc/current/frontend.html#adding-more-features
     */
    .cleanupOutputBeforeBuild()

    // Displays build status system notifications to the user
    .enableBuildNotifications()

    .enableSourceMaps(!Encore.isProduction())
    // enables hashed filenames (e.g. app.abc123.css)
    .enableVersioning(Encore.isProduction())

    // Configure JS and CSS minimizers
    // .configureJsMinimizerPlugin((options, MinimizerPlugin) => {
    //     options.minify = MinimizerPlugin.esbuildMinify
    // })
    // .configureCssMinimizerPlugin((options, MinimizerPlugin) => {
    //     options.minify = MinimizerPlugin.lightningCssMinify;
    // })

    // configure Babel
    .configureBabel((config) => {
        config.plugins.push(['polyfill-corejs3', { method: 'usage-global', version: '3.49' }]);
    }, {
        exclude: /(node_modules|assets[\\/]vendor[\\/]foliate-js)/
    })

    // enables Sass/SCSS support
    //.enableSassLoader()

    // uncomment if you use TypeScript
    //.enableTypeScriptLoader()

    // uncomment if you use React
    .enableReactPreset((options) => {
        options.runtime = 'automatic';
        options.development = !Encore.isProduction();
    })

    // uncomment to get integrity="..." attributes on your script & link tags
    // requires WebpackEncoreBundle 1.4 or higher
    //.enableIntegrityHashes(Encore.isProduction())

    // uncomment if you're having problems with a jQuery plugin
    //.autoProvidejQuery()
;

export default await Encore.getWebpackConfig();
