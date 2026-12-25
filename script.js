/**
 * The admin page: checks the model, counts the waiting pages, and updates the embeddings in short
 * requests, one after another. Closing the tab ends the update.
 */
jQuery(function () {
    const $page = jQuery('.plugin_eniglore');
    if (!$page.length) return;

    const lang = LANG.plugins.eniglore;
    const $waiting = $page.find('.waiting');
    const $update = $page.find('button.update');
    const $stop = $page.find('button.stop');
    const $progress = $page.find('progress');
    const $result = $page.find('.result');
    let stopped = false;

    function text(key, values) {
        return lang[key].replace(/\{(\w+)\}/g, function (all, name) {
            return values[name];
        });
    }

    function ask(op, from) {
        return jQuery.post(DOKU_BASE + 'lib/exe/ajax.php', {
            call: 'plugin_eniglore',
            op: op,
            from: from,
            sectok: $page.data('sectok')
        }, null, 'json');
    }

    /** Ask for step after step. Calls each(sum, share) after a step and done(sum) at the end. */
    function run(op, each, done) {
        const sum = {count: 0, done: 0, failed: [], end: 'finished'};

        /** Ask again a little later, unless the user stopped the run */
        function later(from, fails) {
            if (stopped) {
                sum.end = 'stopped';
                return done(sum);
            }
            each(sum, null);
            setTimeout(function () {
                next(from, fails);
            }, 3000);
        }

        function next(from, fails) {
            ask(op, from).done(function (step) {
                if (step.busy) return later(from, 0);
                if (step.error) {
                    sum.end = 'health_' + step.error;
                    return done(sum);
                }
                sum.count += step.waiting;
                sum.done += step.done;
                sum.failed = sum.failed.concat(step.failed);
                if (step.stop) {
                    sum.end = 'gave_up';
                    return done(sum);
                }
                if (step.next === null) return done(sum);
                each(sum, step.next / step.total);
                if (stopped) {
                    sum.end = 'stopped';
                    return done(sum);
                }
                next(step.next, 0);
            }).fail(function (request) {
                // the web server ended a long request: the wiki may still work, or leaves that page out next time
                if ((request.status === 0 || request.status >= 500) && fails < 2) return later(from, fails + 1);
                sum.end = 'no_answer';
                done(sum);
            });
        }

        next(0, 0);
    }

    function count() {
        $waiting.text(text('counting', {percent: 0}));
        run('count', function (sum, share) {
            if (share !== null) $waiting.text(text('counting', {percent: Math.round(share * 100)}));
        }, function (sum) {
            $waiting.text(sum.end === 'finished' ? text('waiting', sum) : text(sum.end, sum));
            $update.prop('hidden', sum.end !== 'finished');
        });
    }

    $update.on('click', function () {
        stopped = false;
        $update.prop('hidden', true);
        $stop.prop({hidden: false, disabled: false});
        $progress.prop('hidden', false).val(0);
        $result.text(text('running', {done: 0}));
        run('update', function (sum, share) {
            if (share !== null) $progress.val(share);
            $result.text(text(share === null ? 'busy' : 'running', sum));
        }, function (sum) {
            $stop.prop('hidden', true);
            $progress.prop('hidden', true);
            $result.text(text(sum.end, sum));
            if (sum.failed.length) {
                $result.append('<br>', document.createTextNode(text('failed_pages', {pages: sum.failed.join(', ')})));
            }
            count();
            health();
            states();
        });
    });

    $stop.on('click', function () {
        stopped = true;
        $stop.prop('disabled', true);
    });

    function health() {
        const $health = $page.find('.health').removeClass('ok bad').text(lang.checking);
        ask('health', 0).done(function (answer) {
            $health.text(lang['health_' + answer.health]);
            if (answer.health !== 'no_aichat') $health.addClass(answer.health === 'ok' ? 'ok' : 'bad');
        }).fail(function () {
            $health.addClass('bad').text(lang.no_answer);
        });
    }

    function states() {
        ask('states', 0).done(function (answer) {
            $page.find('.state').each(function () {
                const state = answer.states[jQuery(this).data('number')];
                if (state) jQuery(this).text(lang['state_' + state]);
            });
        });
    }

    count();
    health();
    states();
});
