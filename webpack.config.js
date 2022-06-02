const path = require('path');

const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const webpack = require('webpack');
const LodashModuleReplacementPlugin = require('lodash-webpack-plugin');
const TerserPlugin = require('terser-webpack-plugin');
// const BundleAnalyzerPlugin = require('webpack-bundle-analyzer').BundleAnalyzerPlugin;
// const CompressionPlugin = require('compression-webpack-plugin');
const ZipFilesPlugin = require('webpack-zip-files-plugin');
const PACKAGE = require('./package.json');
const { version } = PACKAGE;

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
            'js/settings': path.resolve(__dirname, 'src/apps/setting'),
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
                // {
                //     test: /\.(css|scss)$/,
                //     use: [
                //         {
                //             loader: MiniCssExtractPlugin.loader,
                //         },
                //         'css-loader',
                //         {
                //             loader: 'postcss-loader',
                //             options: {
                //                 // plugins: [require('autoprefixer')],
                //                 plugins: () => [autoprefixer()]
                //             },
                //         },
                //         {
                //             loader: 'sass-loader',
                //             query: {
                //                 outputStyle: mode === 'production' ? 'compressed' : 'nested',
                //             },
                //         },
                //     ],
                // },
                {
                // Extract any SCSS content and minimize
                    test: /\.scss$/,
                    use: [                       
                        MiniCssExtractPlugin.loader,
                        { loader: 'css-loader', options: { importLoaders: 1 } },                    
                        {
                            loader: 'postcss-loader'                        
                        },                    
                        {
                            loader: 'sass-loader',
                            options: {                            
                                plugins: () => [autoprefixer()]
                            }
                        }                    
                    ]
                },
                {
                    // Extract any CSS content and minimize
                    test: /\.css$/,
                    use: [
                        MiniCssExtractPlugin.loader,
                        { loader: 'css-loader', options: { importLoaders: 1 } },
                        { loader: 'postcss-loader' }
                    ]
                }   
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
                                dist: 'wp-mail-log/assets',
                            },
                            {
                                src: path.join(__dirname, 'wp-mail-log.php'),
                                dist: 'wp-mail-log/wp-mail-log.php',
                            },
                            {
                                src: path.join(__dirname, 'includes'),
                                dist: 'wp-mail-log/includes',
                            },
                            {
                                src: path.join(__dirname, 'freemius'),
                                dist: 'wp-mail-log/freemius',
                            },
                            {
                                src: path.join(__dirname, 'classes'),
                                dist: 'wp-mail-log/classes',
                            },
                            {
                                src: path.join(__dirname, 'readme.txt'),
                                dist: 'wp-mail-log/readme.txt',
                            },
                        ],
                        output: path.join(__dirname, `./zip/wp-mail-log-${version}`),
                        format: 'zip',
                    }),
                ]),
        ],
    };
};