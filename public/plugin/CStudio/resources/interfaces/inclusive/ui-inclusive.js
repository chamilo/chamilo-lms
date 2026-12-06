
var termAdapt = "Adapting the display to your needs";
var termAccessible = "Acces";
var termPersonalize = "Customise your display";
var termAccessibility = "Accessibility";
var termRedimFont = "Character resizing";

var termMinFont = "Decrease font size";
var termNorFont = "Reset font size";
var termMaxFont = "Increase font size";

var termAdaptFont = "Adapted font";
var termClassic = "Classic";
var termDys = "Dyslexia";
var termContrast = "Constrast";
var termNone = 'None';
var termContrastStrong = 'High contrast';
var termReading = 'Reading aids';
var termReadingLines = 'Colored lines';
var termReadingSpacing = 'Word spacing';
var termReadingUnsupported = 'Colored lines are not supported by this browser.';

function tradAllPanel() {
    
    if (projLang=='fr') {
        termAdapt = "Adaptation de l\'affichage à vos besoins";
        termAccessible = "Acces";
        termPersonalize = "Personnalisez votre affichage";
        termAccessibility = "Access";
        termRedimFont = "Redimensionnement des caractères";
        termMinFont = "Diminuer la taille des caractères";
        termNorFont = "Réinitialiser la taille des caractères";
        termMaxFont = "Augmenter la taille des caractères";
        termAdaptFont = "Police de caractère adaptée";
        termClassic = "Classique";
        termDys = "Dyslexie";
        termContrast = "Constraste";
        termNone = 'Aucun';
        termContrastStrong = 'Contraste fort';
        termReading = 'Aides à la lecture';
        termReadingLines = 'Lignes colorées';
        termReadingSpacing = 'Espacement des mots';
        termReadingUnsupported = 'Les lignes colorées ne sont pas prises en charge par ce navigateur.';
    }
    
    if (projLang=='es') {
        termAdapt = "Adaptar la pantalla a sus necesidades";
        termAccessible = "Acces";
        termPersonalize = "Personalice su pantalla";
        termAccessibility = "Acces";
        termRedimFont = "Redimensionamiento de caracteres";
        termMinFont = "Aumentar el tamaño de letra";
        termNorFont = "Restablecer tamaño de fuente";
        termMaxFont = "Aumentar el tamaño de letra";
        termAdaptFont = "Fuente adecuada";
        termClassic = "Classic";
        termDys = "Dislexia";
        termContrast = "Constraste";
        termNone = 'Sin';
        termContrastStrong = 'Alto contraste';
        termReading = 'Ayudas de lectura';
        termReadingLines = 'Líneas de colores';
        termReadingSpacing = 'Espaciado de palabras';
        termReadingUnsupported = 'Este navegador no admite las líneas de colores.';
    }

}

function addAccessPanel() {

    if (!document.getElementById("access_panel_inclusive")){

        var ludiiconplus = 'img/classique/icon_inclusive_35.png';
        
        tradAllPanel();

        var h = '<a id="access_panel_inclusive" onClick="inclusiveShow();" ';
		h += ' style="cursor:pointer;position:fixed;background-color:#21618C;z-index:9999997;';
        h += 'border-start-start-radius:4px;border-end-start-radius:4px;';
        h += 'width:36px;height:94px;inset-inline-end:0px;top: calc(50% - 50px);" >';

        h += '<p style="color:white;font-size:11px;line-height:1.3;text-align:center;margin:0px;padding:0px;margin-top:4px;" >' + termAccessible + '</p>';
		h += '<img id="studioeltools" src="'+ ludiiconplus + '" ';
        h += ' alt="'+termAdapt+'" title="'+termAdapt+'" ';
        h += ' style="cursor:pointer;margin-inline-start:1px;" /> ';
		h += '</a>';
        
        var closeiconplus = 'img/classique/cross_mini.png';
        
        h += '<div id="params_close" onCLick="inclusiveHidePanel();" ';
        h += ' style="position:fixed;top:calc(50% - 72px);width:20px;height:20px;';
        h += 'z-index: 9999998;bottom:0px;inset-inline-end:0px;" >';
        h += '<img id="studioeltools" src="'+ closeiconplus + '" ';
		h += ' alt="Masquer" title="Masquer" style="cursor:pointer;" /> ';
        h += '</div>';

        h += '<div id="params_panel_inclusive" ';
        h += ' style="position:fixed;background-color:white;';
        h += 'border-inline-start:solid 2px #21618C;';
        h += 'border-top:solid 2px #21618C;border-bottom:solid 2px #21618C;';
        h += 'border-start-start-radius:4px;border-end-start-radius:4px;';
        h += 'z-index: 9999999;width:400px;max-width:100vw;top:70px;bottom:20px;inset-inline-end:-400px;overflow-y:auto;" >';

        h += '</div>';
        
        $('body').append(h);
        
        addParamsPanel();

    }

}

function addParamsPanel(){

    var crossiconplus = 'img/classique/cross_white.png';
	
    var h = '<header ';
    h += 'style="position:relative;cursor:pointer;border-bottom:solid 2px #21618C;width:100%;height:55px;padding:0px;" ';
    h += ' >';
    
    h += '<a onClick="inclusiveHide();" ';
    h += 'style="position:absolute;display:block;top:10px;inset-inline-end:10px;padding:9px;margin:0px;';
    h += 'border-radius:4px;width:38px;height:34px;margin:0px;text-align:center;background-color:#dc3545!important;" >';
    h += '<img id="studioeltools" src="'+ crossiconplus + '" /> ';
    h += '</a>';
    h += '</header>';
    
    h += '<p ';
    h += 'style="text-align:center;padding:10px;padding-top:13px;margin:0px;font-size:17px;" >';
    h += termPersonalize + '</p>';

    h += '<p ';
    h += 'style="font-weight:bold;text-align:center;padding-top:13px;padding-top:20px;margin:0px;font-size:16px;color:#1A5276;" >';
    h += termAccessibility + '</p>';
    
    var decTitle = 'padding:1px;padding-top:36px;'

    h += '<p ';
    h += 'style="text-align:center;'+decTitle+'margin:0px;font-size:16px;" >';
    h += termRedimFont + '</p>';
    
    h += '<div style="text-align:center;" >';
    

    var hdiv = ' style="height:40px;text-decoration:none;overflow:hidden;" ';
    h += '<div class="btn-group">';
    h += '<a '+hdiv+' title="'+termMinFont+'"  href="#" class="bloc_decrease_font btn btn-default">';
    h += '<em style="font-size:11px;font-weight:bold;text-decoration:none;" >A</em>';
    h += '</a>';
    h += '<a '+hdiv+' title="'+termNorFont+'"  href="#" class="bloc_reset_font btn btn-default">';
    h += '<em style="font-size:15px;font-weight:bold;text-decoration:none;" class="fa fa-font">A</em>';
    h += '</a>';
    h += '<a '+hdiv+' title="'+termMaxFont+'"  href="#" class="bloc_increase_font btn btn-default">';
    h += '<em style="font-size:19px;font-weight:bold;text-decoration:none;" class="fa fa-font">A</em>';
    h += '</a>';
    h += '</div>';

    h += '</div>';

    h += '<p ';
    h += 'style="text-align:center;'+decTitle+'margin:0px;font-size:16px;" >';
    h += termAdaptFont + '</p>';

    h += '<div style="text-align:center;" >';
        h += '<div class="btn-group">';
        h += '<a title="Option"  href="#" class="bloc_option_font_0 btn btn-default">';
        h += termClassic;
        h += '</a>';
        h += '<a title="Option"  href="#" class="bloc_option_font_1 btn btn-default">';
        h += termDys;
        h += '</a>';
        h += '</div>';
    h += '</div>';

    h += '<p ';
    h += 'style="text-align:center;'+decTitle+'margin:0px;font-size:16px;" >';
    h += termContrast + '</p>';

    h += '<div style="text-align:center;" >';
    h += '<div class="btn-group">';
    h += '<a title="Option"  href="#" class="bloc_colors_0 btn btn-default">';
    h += termNone;
    h += '</a>';
    h += '<a title="Option"  href="#" class="bloc_colors_1 btn btn-default">';
    h += termContrastStrong;
    h += '</a>';
    h += '</div>';

    h += '<p ';
    h += 'style="text-align:center;'+decTitle;
    h += 'margin:0px;font-size:16px;" >' + 'Focus line' + '</p>';

    h += '<div style="text-align:center;" ><div class="btn-group">';
    h += '<a title="Option" href="#" class="bloc_focus_0 btn btn-default">';
    h += 'Active Focus';
    h += '</a></div></div>';

    h += '<p style="text-align:center;'+decTitle+'margin:0px;font-size:16px;" >';
    h += termReading + '</p>';
    h += '<div style="text-align:center;padding-bottom:20px;"><div class="btn-group">';
    h += '<button type="button" id="cstudio-reading-lines" class="btn btn-default" aria-pressed="false">';
    h += termReadingLines + '</button>';
    h += '<button type="button" id="cstudio-reading-spacing" class="btn btn-default" aria-pressed="false">';
    h += termReadingSpacing + '</button></div></div>';

    h += '</div>';

    $("#params_panel_inclusive").html(h);
    cstudioReadingAids.init();

    $(".bloc_reset_font").click(function() {
        storageInclusiveSetParam('value_fontzoom',0);
        applyParamsZoomInclusive();
    });
    $(".bloc_increase_font").click(function(){
        storageInclusiveSetParam('value_fontzoom',1);
        applyParamsZoomInclusive();
    });
    $(".bloc_decrease_font").click(function(){
        storageInclusiveSetParam('value_fontzoom',-1);
        applyParamsZoomInclusive();
    });

    $(".bloc_option_font_0").click(function(){
        storageInclusiveSetParam('value_fontoption',0);
        applyParamsZoomInclusive();
        setTimeout(function(){
            location.reload();
        },100);
    });
    $(".bloc_option_font_1").click(function(){
        storageInclusiveSetParam('value_fontoption',1);
        applyParamsZoomInclusive();
    });

    $(".bloc_colors_0").click(function(){
        storageInclusiveSetParam('value_colorsoption',0);
        applyParamsZoomInclusive();
        setTimeout(function(){
            location.reload();
        },100);
    });
    $(".bloc_colors_1").click(function(){
        storageInclusiveSetParam('value_colorsoption',1);
        applyParamsZoomInclusive();
    });

    $(".bloc_focus_0").click(function(){

        var value_focusoption = storageInclusiveGetParam('value_focusoption');
        if (value_focusoption!=1) {
            value_focusoption = 1;
            $(".bloc_focus_0").css("background-color","white");
            $(".bloc_focus_0").css("color","#626567");
        } else {
            value_focusoption = 0;
            $(".bloc_focus_0").css("background-color","#626567");
            $(".bloc_focus_0").css("color","white");
        }
        storageInclusiveSetParam('value_focusoption',value_focusoption);

        applyFocusLineDiv();
    });

}
var originNavbarFont = "";


function applyFocusLineDiv(){
    
    var value_focusoption = storageInclusiveGetParam('value_focusoption');

    if (value_focusoption!=1) {
        value_focusoption = 0;
        $(".bloc_focus_0").css("background-color","white");
        $(".bloc_focus_0").css("color","#626567");
    } else {
        $(".bloc_focus_0").css("background-color","#626567");
        $(".bloc_focus_0").css("color","white");
    }

    if (value_focusoption==1) {
        if (!document.getElementById("focus_line_div")) {
            var h = '<div id="focus_line_div" style="position:fixed;';
            h += 'top:500px;inset-inline-start:0px;inset-inline-end:0px;bottom:0px;opacity:0.8;';
            h += 'bottom:0px;background-color:black;z-index:9999;" ></div>';
            h += '<div id="focus_line_div_2" style="position:fixed;';
            h += 'top:-1050px;inset-inline-start:0px;inset-inline-end:0px;height:1000px;opacity:0.8;';
            h += 'bottom:0px;background-color:black;z-index:9999;" ></div>';
            $("body").append(h);
            installMouseTrackingDocFocus();
        }
        $('#focus_line_div').show();
        $('#focus_line_div_2').show();
        inclusiveHide();
    } else {
        if (document.getElementById("focus_line_div")) {
            $('#focus_line_div').hide();
            $('#focus_line_div_2').hide();
        }
    }

}

function installMouseTrackingDocFocus() {
    
    $(document).mousemove(function(e){
        var x = e.pageX;
        var y = e.pageY;
        y = y - $(window).scrollTop();
        $('#focus_line_div').css('top',(y+60)+'px');
        $('#focus_line_div_2').css('top',(y-1120)+'px');
    });

    $(document).scroll(function(e){
        var x = e.pageX;
        var y = e.pageY;
        y = y - $(window).scrollTop();
        $('#focus_line_div').css('top',(y+60)+'px');
        $('#focus_line_div_2').css('top',(y-1120)+'px');
    });

}

function applyParamsZoomInclusive() {

    var value_colorsoption = storageInclusiveGetParam('value_colorsoption');

    $(".bloc_colors_0").css("background-color","white");
    $(".bloc_colors_0").css("color","#626567");
    $(".bloc_colors_1").css("background-color","white");
    $(".bloc_colors_1").css("color","#626567");

    if (value_colorsoption==0) {
        $(".bloc_colors_0").css("background-color","#626567");
        $(".bloc_colors_0").css("color","white");
    }

    if (value_colorsoption==1) {

        $(".bloc_colors_1").css("background-color","#626567");
        $(".bloc_colors_1").css("color","white");
        
        $("ul.list-teachdoc li").css("color","black").css("font-weight","bold").css("background-color","white");

        $("h2").css("color","black").css("background-color","white").css("font-weight","bold");
        $("h2").css("box-shadow","none").css("margin-left","-15px");
        $("h2").css("border","solid 1px black").css("padding-top","20px").css("padding-bottom","20px");
        $("h1").css("color","black").css("background-color","white").css("font-weight","bold");
        
        $(".panel-default").css("border","solid 2px black");

        $("body").css("background","white");
        $("body").css("background-color","white!important");

    }

    var value_fontoption = storageInclusiveGetParam('value_fontoption');

    $(".bloc_option_font_0").css("background-color","white");
    $(".bloc_option_font_0").css("color","#626567");
    $(".bloc_option_font_1").css("background-color","white");
    $(".bloc_option_font_1").css("color","#626567");

    if (value_fontoption==0) {
        $("ul.navbar-nav").css("font-family",originNavbarFont);
        $("h1,h2,h3,.menu-content,a,p").css("font-family",originNavbarFont);
        $("ul.navbar-nav").css("zoom","100%");
        $(".panel-heading a").css("zoom","100%");
        $(".bloc_option_font_0").css("background-color","#626567");
        $(".bloc_option_font_0").css("color","white");
    }
    if (value_fontoption==1) {
        $("ul.navbar-nav").css("font-family","OpenDyslexic , OpenDyslexicie");
        $("h1,h2,h3,.menu-content,a,p,.teachdoctextContent,.quizzTextTd").css("font-family","OpenDyslexic , OpenDyslexicie");
        $("ul.list-teachdoc li").css("zoom","115%").css("font-family","OpenDyslexic , OpenDyslexicie");
        $(".bloc_option_font_1").css("background-color","#626567");
        $(".bloc_option_font_1").css("color","white");
    }

    var value_fontzoom = storageInclusiveGetParam('value_fontzoom');

    $(".bloc_decrease_font").css("background-color","white");
    $(".bloc_decrease_font").css("color","#626567");
    $(".bloc_reset_font").css("background-color","white");
    $(".bloc_reset_font").css("color","#626567");
    $(".bloc_increase_font").css("background-color","white");
    $(".bloc_increase_font").css("color","#626567");

    if (value_fontzoom==-1) {
        document.body.style.zoom = "90%";
        $(".bloc_decrease_font").css("background-color","#626567");
        $(".bloc_decrease_font").css("color","white");
    }
    if (value_fontzoom==0) {
        document.body.style.zoom = "100%";
        $(".bloc_reset_font").css("background-color","#626567");
        $(".bloc_reset_font").css("color","white");
    }
    if (value_fontzoom==1) {
        document.body.style.zoom = "110%";
        $(".bloc_increase_font").css("background-color","#626567");
        $(".bloc_increase_font").css("color","white");
    }

    var value_focusoption = storageInclusiveGetParam('value_focusoption');
    if (value_focusoption==1) {
        $(".bloc_focus_0").css("background-color","#626567");
        $(".bloc_focus_0").css("color","white");
        applyFocusLineDiv();
    } else {
        $(".bloc_focus_0").css("background-color","white");
        $(".bloc_focus_0").css("color","#626567");
    }

    cstudioReadingAids.refresh();
}

// Keep the authored markup intact: highlight actual rendered text ranges rather
// than wrapping words in spans or inserting line breaks into the lesson.
var cstudioReadingAids = (function () {
    const selector = '.teachdoctextContent';
    const excluded = 'script, style, button, input, textarea, select, [contenteditable="true"], svg, [aria-hidden="true"]';
    const panel = '#params_panel_inclusive, #access_panel_inclusive, #params_close, #focus_line_div, #focus_line_div_2';
    const names = ['cstudio-reading-green', 'cstudio-reading-red', 'cstudio-reading-blue'];
    const colors = ['#185c37', '#982828', '#184c8b'];
    const backgrounds = ['#edf8f0', '#fff0f0', '#edf4ff'];
    const supported = typeof CSS !== 'undefined' && !!CSS.highlights && typeof Highlight === 'function';
    const observed = new Set();
    let linesEnabled = false;
    let spacingEnabled = false;
    let timer;
    let mutations;
    let sizes;

    function read(key) {
        try {
            return window.localStorage.getItem(key) === '1';
        } catch (error) {
            return false;
        }
    }

    function save(key, value) {
        try {
            window.localStorage.setItem(key, value ? '1' : '0');
        } catch (error) {
            // Reading aids remain usable when storage is unavailable in a SCORM player.
        }
    }

    function updateButton(id, enabled) {
        const button = document.getElementById(id);
        button.setAttribute('aria-pressed', String(enabled));
        button.style.backgroundColor = enabled ? '#626567' : 'white';
        button.style.color = enabled ? 'white' : '#626567';
    }

    function installStyles() {
        if (document.getElementById('cstudio-reading-aids-style')) {
            return;
        }
        const style = document.createElement('style');
        style.id = 'cstudio-reading-aids-style';
        style.textContent = 'html[data-cstudio-reading-spacing] ' + selector + ' { word-spacing: 0.25em !important; }';
        if (supported) {
            names.forEach(function (name, index) {
                // Pair text and background colors to preserve contrast over authored backgrounds.
                style.textContent += '::highlight(' + name + ') { color: ' + colors[index] + '; background-color: ' + backgrounds[index] + '; }';
            });
        }
        document.head.appendChild(style);
    }

    function rects(range) {
        return Array.from(range.getClientRects()).filter(function (rect) {
            return rect.width > 0 && rect.height > 0;
        });
    }

    function sameLine(line, rect) {
        const center = rect.top + rect.height / 2;
        return Math.abs(line.center - center) <= Math.min(line.height, rect.height) * 0.45;
    }

    function addRange(lines, range, rect) {
        let line = lines.find(function (candidate) {
            return sameLine(candidate, rect);
        });
        if (!line) {
            line = {center: rect.top + rect.height / 2, height: rect.height, ranges: []};
            lines.push(line);
        }
        line.ranges.push(range);
    }

    function collectLines(block) {
        const lines = [];
        const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                const parent = node.parentElement;
                if (!parent || parent.closest(excluded) || !node.data.trim() || getComputedStyle(parent).visibility !== 'visible') {
                    return NodeFilter.FILTER_REJECT;
                }
                return NodeFilter.FILTER_ACCEPT;
            }
        });
        let node;
        while ((node = walker.nextNode())) {
            // Measure words first; only split into characters if a word wraps.
            for (const match of node.data.matchAll(/\S+/gu)) {
                const range = document.createRange();
                range.setStart(node, match.index);
                range.setEnd(node, match.index + match[0].length);
                const fragments = rects(range);
                if (!fragments.length) {
                    continue;
                }
                const first = fragments[0];
                const line = {center: first.top + first.height / 2, height: first.height};
                if (fragments.every(function (rect) { return sameLine(line, rect); })) {
                    addRange(lines, range, first);
                    continue;
                }
                let offset = match.index;
                for (const character of match[0]) {
                    const part = document.createRange();
                    part.setStart(node, offset);
                    offset += character.length;
                    part.setEnd(node, offset);
                    const rect = rects(part)[0];
                    if (rect) {
                        addRange(lines, part, rect);
                    }
                }
            }
        }
        return lines.sort(function (a, b) { return a.center - b.center; });
    }

    function clear() {
        if (supported) {
            names.forEach(function (name) { CSS.highlights.delete(name); });
        }
    }

    function render() {
        if (!linesEnabled) {
            return;
        }
        const blocks = Array.from(document.querySelectorAll(selector)).filter(function (block) {
            return !block.parentElement.closest(selector);
        });
        if (sizes) {
            observed.forEach(function (block) {
                if (!blocks.includes(block)) {
                    sizes.unobserve(block);
                    observed.delete(block);
                }
            });
            blocks.forEach(function (block) {
                if (!observed.has(block)) {
                    sizes.observe(block);
                    observed.add(block);
                }
            });
        }
        const highlights = names.map(function () { return new Highlight(); });
        blocks.forEach(function (block) {
            if (!block.getClientRects().length || block.closest(excluded)) {
                return;
            }
            collectLines(block).forEach(function (line, index) {
                line.ranges.forEach(function (range) { highlights[index % names.length].add(range); });
            });
        });
        names.forEach(function (name, index) { CSS.highlights.set(name, highlights[index]); });
    }

    function refresh() {
        if (!linesEnabled) {
            return;
        }
        clearTimeout(timer);
        timer = setTimeout(render, 60);
    }

    function setLines(enabled) {
        linesEnabled = supported && enabled;
        updateButton('cstudio-reading-lines', linesEnabled);
        save('cstudioReadingLineColors', linesEnabled);
        if (!linesEnabled) {
            clearTimeout(timer);
            if (mutations) {
                mutations.disconnect();
            }
            if (sizes) {
                sizes.disconnect();
                observed.clear();
            }
            window.removeEventListener('resize', refresh);
            if (document.fonts) {
                document.fonts.removeEventListener('loadingdone', refresh);
            }
            clear();
            return;
        }
        mutations = new MutationObserver(function (records) {
            if (records.some(function (record) {
                const element = record.target.nodeType === Node.ELEMENT_NODE ? record.target : record.target.parentElement;
                if (!element || element.closest(panel)) {
                    return false;
                }
                if (element.closest(selector)) {
                    return true;
                }
                if (record.type === 'attributes') {
                    return !!element.querySelector(selector);
                }
                // Ignore unrelated player animations and counters, but detect replaced pages.
                return Array.from(record.addedNodes).concat(Array.from(record.removedNodes)).some(function (node) {
                    return node.nodeType === Node.ELEMENT_NODE && (node.matches(selector) || node.querySelector(selector));
                });
            })) {
                refresh();
            }
        });
        mutations.observe(document.body, {subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['class', 'style', 'hidden', 'aria-hidden']});
        if (typeof ResizeObserver === 'function') {
            sizes = new ResizeObserver(refresh);
        }
        window.addEventListener('resize', refresh);
        if (document.fonts) {
            document.fonts.ready.then(refresh);
            document.fonts.addEventListener('loadingdone', refresh);
        }
        refresh();
    }

    function setSpacing(enabled) {
        spacingEnabled = enabled;
        document.documentElement.toggleAttribute('data-cstudio-reading-spacing', enabled);
        updateButton('cstudio-reading-spacing', enabled);
        save('cstudioReadingWordSpacing', enabled);
        refresh();
    }

    function init() {
        installStyles();
        const lines = document.getElementById('cstudio-reading-lines');
        const spacing = document.getElementById('cstudio-reading-spacing');
        if (!supported) {
            lines.disabled = true;
            lines.title = termReadingUnsupported;
            lines.setAttribute('aria-label', termReadingLines + '. ' + termReadingUnsupported);
        }
        lines.addEventListener('click', function () { setLines(!linesEnabled); });
        spacing.addEventListener('click', function () { setSpacing(!spacingEnabled); });
        setSpacing(read('cstudioReadingWordSpacing'));
        setLines(read('cstudioReadingLineColors'));
    }

    return {init: init, refresh: refresh};
})();

setTimeout(function(){
    addAccessPanel();
    originNavbarFont = $("ul.navbar-nav").css("font-family");
    applyParamsZoomInclusive();
},300);

setTimeout(function(){
    applyParamsZoomInclusive();
},700);

function inclusiveShow(){

    $("#params_panel_inclusive").animate({
        right: "0px"
    },600, function() {

    });
    
}

function inclusiveHidePanel(){

    $("#access_panel_inclusive,#params_close").animate({
        right: "-74px"
    },600, function() {

    });
    
}

function inclusiveHide(){

    $("#params_panel_inclusive").animate({
        right: "-400px"
    },600, function() {

    });
    
}

function storageInclusiveGetParam(name){
    try {
        return parseInt(window.localStorage.getItem(name));
    } catch (error) {
        return NaN;
    }
}

function storageInclusiveSetParam(name,val){
    try {
        window.localStorage.setItem(name,val);
    } catch (error) {
        // The SCORM player may block browser storage.
    }
}