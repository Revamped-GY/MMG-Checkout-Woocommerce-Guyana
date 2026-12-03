(function($){
  'use strict';

  // Give each row its own index: products[0][qty], products[1][qty] and so on.
  function reindex($list, prefix){
    $list.children('.mmgwc-item-row').each(function(i){
      $(this).find('select, input, textarea').each(function(){
        var name = $(this).attr('name');
        if(name){
          $(this).attr('name', name.replace(new RegExp('^' + prefix + '\\[\\d+\\]'), prefix + '[' + i + ']'));
        }
      });
    });
  }

  function addRow(listId, templateId, prefix){
    var $list = $('#' + listId);
    var template = document.getElementById(templateId);
    if(!$list.length || !template){ return; }
    var row = template.content.firstElementChild.cloneNode(true);
    $list.append(row);
    reindex($list, prefix);
    // WooCommerce enhances new product search fields on this event.
    $(document.body).trigger('wc-enhanced-select-init');
    $(row).find('select, input').first().trigger('focus');
  }

  function removeRow($button, prefix){
    var $row = $button.closest('.mmgwc-item-row');
    var $list = $row.parent();
    if($list.children('.mmgwc-item-row').length <= 1){
      $row.find('select').val(null).trigger('change');
      $row.find('input').each(function(){ this.value = this.defaultValue; });
      return;
    }
    $row.remove();
    reindex($list, prefix);
  }

  $(function(){
    $('#mmgwc-pr-add-product').on('click', function(){ addRow('mmgwc-pr-products', 'mmgwc-pr-product-template', 'products'); });
    $('#mmgwc-pr-add-custom').on('click', function(){ addRow('mmgwc-pr-custom', 'mmgwc-pr-custom-template', 'custom_items'); });
    $(document).on('click', '.mmgwc-pr-remove', function(){ removeRow($(this), 'products'); });
    $(document).on('click', '.mmgwc-pr-remove-custom', function(){ removeRow($(this), 'custom_items'); });
    $(document.body).trigger('wc-enhanced-select-init');
  });

})(jQuery);
