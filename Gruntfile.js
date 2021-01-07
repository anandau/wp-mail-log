const sass = require('node-sass');

// our wrapper function (required by grunt and its plugins)
// all configuration goes inside this function
module.exports = function(grunt) {

    // CONFIGURE GRUNT
    grunt.initConfig({
        // get the configuration info from package.json file
        // this way we can use things like name and version (pkg.name)
        pkg: grunt.file.readJSON('package.json'),

        cssmin: {
            target: {
                files: [{
                    expand: true,
                    cwd: 'assets/css',
                    src: ['*.css', '!*.min.css'],
                    dest: 'assets/css',
                    ext: '.min.css'
                }]
            }
        },

        uglify: {
            options: {
                mangle: true
            },
            all_vendor_js: {
                files: [
                    {
                        expand: true,
                        cwd: "assets/js/",
                        src: ["*.js", "!*.min.js"],
                        dest: "assets/js",
                        ext: ".min.js"
                    }
                ]
            }
        },
        compass: {                  // Task
            dist: {                   // Target
                options: {              // Target options
                    sassDir: 'assets/css/',
                    cssDir: 'assets/css/',
                }
            }
        },
        sass: {
            options: {
                'implementation': sass
            },
            dist: {
                files: [{
                    expand: true,
                    cwd: 'assets/css/',
                    src: ['*.scss'],
                    dest: 'assets/css',
                    ext: '.css'
                }]
            }
        },
        copy: {
            main: {
                files: [

                    // includes files within path and its sub-directories
                    {expand: true, src: [
                            'swiss-knife-edd.php',
                            'assets/**',
                            'classes/**',
                            'controls/**',
                            'includes/**',

                        ], dest: 'dist/swiss-knife-edd/'}
                ]
            }
        },
        compress: {
            main: {
                options: {
                    archive: 'dist/swiss-abc.zip'
                },
                files: [
                    {expand: true, cwd: 'dist/', src: ['swiss-knife-edd/**'], dest: ''}, // makes all src relative to cwd
                ]
            }
        }

    });

    // Load the plugin that provides the "cssmin" task
    grunt.loadNpmTasks('grunt-contrib-cssmin');

    // Load the plugin that provides the "uglify" task
    grunt.loadNpmTasks('grunt-contrib-uglify-es');

    // Load NPM Copy Task
    grunt.loadNpmTasks('grunt-contrib-copy');

    // Load NPM Compress Task
    grunt.loadNpmTasks('grunt-contrib-compress');

    // Sass file to css
    grunt.loadNpmTasks('grunt-sass');

    grunt.loadNpmTasks('grunt-contrib-compass');

    // Default task(s)
    grunt.registerTask('default', [ 'sass', 'cssmin', 'uglify']);

    grunt.registerTask('release', [ 'sass', 'cssmin', 'uglify', 'copy']);
};