// our wrapper function (required by grunt and its plugins)
// all configuration goes inside this function
module.exports = function(grunt) {

    // CONFIGURE GRUNT
    grunt.initConfig({
        // get the configuration info from package.json file
        // this way we can use things like name and version (pkg.name)
        pkg: grunt.file.readJSON('package.json'),

        copy: {
            main: {
                files: [

                    // includes files within path and its sub-directories
                    {expand: true, cwd: '..', src: ['wp-mail-log.php', 'readme.txt', 'assets/**', 'build/**', 'classes/**', 'includes/**', 'vendor-prefixed/**'], dest: '../dist/wp-mail-log/'}
                ]
            }
        }

    });

    // Load the plugin that provides the "cssmin" task
   
    // Load NPM Copy Task
    grunt.loadNpmTasks('grunt-contrib-copy');

    grunt.registerTask('release', ['copy']);
};