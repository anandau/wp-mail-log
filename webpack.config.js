const path = require('path');

const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const webpack = require('webpack');
const LodashModuleReplacementPlugin = require('lodash-webpack-plugin');
const TerserPlugin = require('terser-webpack-plugin');
// const BundleAnalyzerPlugin = require('webpack-bundle-analyzer').BundleAnalyzerPlugin;
// const CompressionPlugin = require('compression-webpack-plugin');
const ZipFilesPlugin = require('webpack-zip-files-plugin');


module.exports = (env, options) => {
    const { mode } = options;
    return {
        optimization: {
            minimize: mode === 'production',

        },
        watch: mode !== 'production',
        watchOptions: {
            poll: 1000,
            ignored: ['node_modules'],
        },
        devtool: mode === 'production' ? 'cheap-source-map' : 'source-map',
        entry: {
            'js/app': path.resolve(__dirname, 'src/apps/app'),
        },
        output: {
            filename: '[name].js',
            path: path.resolve(__dirname, 'assets'),
        },

        resolve: {
            extensions: ['.js', '.jsx', '.css'],
        },
        module: {
            rules: [
                {
                    test: /\.jsx|js?$/,
                    exclude: /node_modules/,
                    loader: 'babel-loader',
                    query: {
                        presets: ['@babel/preset-env', '@babel/preset-react'],
                        plugins: ['@babel/plugin-syntax-dynamic-import'],
                    },
                },
                {
                    test: /\.(png|jpg|gif|svg)$/i,
                    use: [
                        {
                            loader: 'url-loader',
                            options: {
                                limit: 8192,
                            },
                        },
                    ],
                },
                {
                    test: /\.(css|scss)$/,
                    use: [
                        {
                            loader: MiniCssExtractPlugin.loader,
                        },
                        'css-loader',
                        {
                            loader: 'postcss-loader',
                            options: {
                                plugins: [require('autoprefixer')],
                            },
                        },
                        {
                            loader: 'sass-loader',
                            query: {
                                outputStyle: mode === 'production' ? 'compressed' : 'nested',
                            },
                        },
                    ],
                },
            ],
        },
        plugins: [
            new MiniCssExtractPlugin({
                filename: '[name].css',
                chunkFilename: '[id].css',
            }),
            new webpack.ContextReplacementPlugin(/moment[\/\\]locale$/, /en/),
            // new webpack.IgnorePlugin(/redux-logger/), // for ignoring redux logs.
            new LodashModuleReplacementPlugin(),
            // new BundleAnalyzerPlugin(), //for analyzing bundle
            // new CompressionPlugin(), for generating gZipped files.
            ...(mode !== 'production'
                ? []
                : [
                    new ZipFilesPlugin({
                        entries: [
                            {
                                src: path.join(__dirname, 'assets'),
                                dist: 'form-vibes/assets',
                            },
                            {
                                src: path.join(__dirname, 'form-vibes.php'),
                                dist: 'form-vibes/form-vibes.php',
                            },
                            {
                                src: path.join(__dirname, 'inc'),
                                dist: 'form-vibes/inc',
                            },
                            {
                                src: path.join(__dirname, 'vendor'),
                                dist: 'form-vibes/vendor',
                            },
                            {
                                src: path.join(__dirname, 'readme.txt'),
                                dist: 'form-vibes/readme.txt',
                            },
                            {
                                src: path.join(__dirname, 'lib'),
                                dist: 'form-vibes/lib',
                            },
                            {
                                src: path.join(__dirname, 'freemius'),
                                dist: 'form-vibes/freemius',
                            },
                        ],
                        output: path.join(__dirname, `./zip/form-vibes-${version}`),
                        format: 'zip',
                    }),
                ]),
        ],
    };
};