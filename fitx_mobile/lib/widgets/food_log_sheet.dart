import 'dart:async';

import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import '../config/nutrition_api.dart';
import '../models/nutrition_models.dart';
import '../screens/barcode_scanner_screen.dart';
import '../theme/app_theme.dart';

Future<void> showFoodLogSheet(
  BuildContext context, {
  required int memberId,
  int? planId,
  DateTime? date,
  String? initialMealType,
  String? barcode,
  FoodLogEntry? existing,
  VoidCallback? onSaved,
}) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    backgroundColor: Theme.of(context).colorScheme.surface,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => _FoodLogSheet(
      memberId: memberId,
      planId: planId,
      date: date,
      initialMealType: initialMealType,
      barcode: barcode,
      existing: existing,
      onSaved: onSaved,
    ),
  );
}

class _FoodLogSheet extends StatefulWidget {
  const _FoodLogSheet({
    required this.memberId,
    this.planId,
    this.date,
    this.initialMealType,
    this.barcode,
    this.existing,
    this.onSaved,
  });

  final int memberId;
  final int? planId;
  final DateTime? date;
  final String? initialMealType;
  final String? barcode;
  final FoodLogEntry? existing;
  final VoidCallback? onSaved;

  @override
  State<_FoodLogSheet> createState() => _FoodLogSheetState();
}

class _FoodLogSheetState extends State<_FoodLogSheet> {
  late final TextEditingController _name;
  late final TextEditingController _brand;
  late final TextEditingController _barcode;
  late final TextEditingController _grams;
  late final TextEditingController _servings;
  late final TextEditingController _calories;
  late final TextEditingController _protein;
  late final TextEditingController _carbs;
  late final TextEditingController _fats;
  late DateTime _date;
  late String _mealType;

  BarcodeProduct? _product;
  String? _lookupError;
  String? _formError;
  bool _isLookingUp = false;
  bool _isSaving = false;
  bool _isDeleting = false;
  bool _autoNutrition = false;

  bool get _isEditing => widget.existing != null;

  @override
  void initState() {
    super.initState();
    final entry = widget.existing;
    _date = widget.date ?? entry?.loggedAt ?? DateTime.now();
    _mealType =
        entry?.mealType ??
        widget.initialMealType ??
        _guessMealType(DateTime.now());
    _name = TextEditingController(text: entry?.foodName ?? '');
    _brand = TextEditingController(text: entry?.brand ?? '');
    _barcode = TextEditingController(
      text: entry?.barcode ?? widget.barcode ?? '',
    );
    _grams = TextEditingController(text: _amountText(entry?.servingGrams));
    _servings = TextEditingController(text: _amountText(entry?.servings ?? 1));
    _calories = TextEditingController(text: _amountText(entry?.calories));
    _protein = TextEditingController(text: _amountText(entry?.proteinG));
    _carbs = TextEditingController(text: _amountText(entry?.carbsG));
    _fats = TextEditingController(text: _amountText(entry?.fatsG));

    final initialBarcode = widget.barcode?.trim();
    if (entry == null && initialBarcode != null && initialBarcode.isNotEmpty) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) unawaited(_lookup(initialBarcode));
      });
    }
  }

  @override
  void dispose() {
    _name.dispose();
    _brand.dispose();
    _barcode.dispose();
    _grams.dispose();
    _servings.dispose();
    _calories.dispose();
    _protein.dispose();
    _carbs.dispose();
    _fats.dispose();
    super.dispose();
  }

  static String _guessMealType(DateTime now) {
    final hour = now.hour;
    if (hour >= 5 && hour < 11) return 'breakfast';
    if (hour >= 11 && hour < 15) return 'lunch';
    if (hour >= 17 && hour < 21) return 'dinner';
    return 'snack';
  }

  static String _amountText(double? value) {
    if (value == null || value == 0) return '';
    if ((value - value.roundToDouble()).abs() < 0.05) {
      return value.round().toString();
    }
    return value.toStringAsFixed(1);
  }

  static void _setAmount(
    TextEditingController controller,
    double value, {
    int decimals = 1,
  }) {
    if (decimals == 0) {
      controller.text = value.round().toString();
      return;
    }
    controller.text = _amountText(value);
  }

  void _refreshProductNutrition() {
    final product = _product;
    if (product == null || !_autoNutrition) return;
    final grams =
        double.tryParse(_grams.text.trim()) ?? product.servingGrams ?? 100;
    final servings = double.tryParse(_servings.text.trim()) ?? 1;
    final factor = (grams / 100) * servings;
    _setAmount(_calories, product.per100g.calories * factor, decimals: 0);
    _setAmount(_protein, product.per100g.proteinG * factor);
    _setAmount(_carbs, product.per100g.carbsG * factor);
    _setAmount(_fats, product.per100g.fatsG * factor);
  }

  Future<void> _lookup(String raw) async {
    final code = raw.trim();
    if (code.isEmpty) return;
    setState(() {
      _isLookingUp = true;
      _lookupError = null;
      _formError = null;
      _barcode.text = code;
    });

    try {
      final product = await NutritionApi.lookupBarcode(code);
      if (!mounted) return;
      setState(() {
        _product = product;
        _isLookingUp = false;
        _autoNutrition = true;
        if (product.name.isNotEmpty) _name.text = product.name;
        if (product.brand.isNotEmpty) _brand.text = product.brand;
        if (product.barcode.isNotEmpty) _barcode.text = product.barcode;
        final grams = product.servingGrams ?? 100;
        _grams.text = _amountText(grams);
        _servings.text = _amountText(widget.existing?.servings ?? 1);
        _refreshProductNutrition();
      });
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _isLookingUp = false;
        _lookupError = e.message;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _isLookingUp = false;
        _lookupError = 'Could not look up this barcode. Check your connection.';
      });
    }
  }

  Future<void> _scan() async {
    final code = await Navigator.of(context).push<String>(
      MaterialPageRoute(builder: (_) => const BarcodeScannerScreen()),
    );
    if (!mounted || code == null) return;
    await _lookup(code);
  }

  Future<void> _pickDate() async {
    final now = DateTime.now();
    final picked = await showDatePicker(
      context: context,
      initialDate: _date,
      firstDate: DateTime(now.year - 2),
      lastDate: now,
    );
    if (picked != null && mounted) {
      setState(() => _date = picked);
    }
  }

  DateTime _loggedAt() {
    final source = widget.existing?.loggedAt ?? DateTime.now();
    return DateTime(
      _date.year,
      _date.month,
      _date.day,
      source.hour,
      source.minute,
      source.second,
    );
  }

  Future<void> _save() async {
    final name = _name.text.trim();
    if (name.isEmpty) {
      setState(() => _formError = 'Food name is required.');
      return;
    }
    final grams = double.tryParse(_grams.text.trim());
    final servings = double.tryParse(_servings.text.trim()) ?? 1;
    if (grams != null && grams <= 0) {
      setState(() => _formError = 'Serving grams must be greater than zero.');
      return;
    }
    if (servings <= 0 || servings > 100) {
      setState(() => _formError = 'Servings must be between 0 and 100.');
      return;
    }

    setState(() {
      _isSaving = true;
      _formError = null;
    });

    try {
      await NutritionApi.saveFoodLog(
        memberId: widget.memberId,
        entryId: widget.existing?.id,
        planId: widget.planId,
        foodName: name,
        brand: _brand.text.trim(),
        barcode: _barcode.text.trim(),
        mealType: _mealType,
        servingGrams: grams,
        servings: servings,
        calories: double.tryParse(_calories.text.trim()) ?? 0,
        proteinG: double.tryParse(_protein.text.trim()) ?? 0,
        carbsG: double.tryParse(_carbs.text.trim()) ?? 0,
        fatsG: double.tryParse(_fats.text.trim()) ?? 0,
        imageUrl: _product?.imageUrl ?? widget.existing?.imageUrl ?? '',
        date: _date,
        loggedAt: _loggedAt(),
      );

      if (!mounted) return;
      final messenger = ScaffoldMessenger.of(context);
      Navigator.of(context).pop();
      widget.onSaved?.call();
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            content: Text(_isEditing ? 'Food entry updated' : 'Food logged'),
          ),
        );
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _isSaving = false;
        _formError = e.message;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _isSaving = false;
        _formError = 'Could not connect to server';
      });
    }
  }

  Future<void> _delete() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Delete food entry?'),
        content: Text(
          'Remove "${widget.existing?.foodName ?? 'this entry'}" from your diary?',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            style: FilledButton.styleFrom(backgroundColor: Colors.red.shade700),
            child: const Text('Delete'),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted) return;

    setState(() {
      _isDeleting = true;
      _formError = null;
    });

    try {
      await NutritionApi.deleteFoodLog(
        memberId: widget.memberId,
        entryId: widget.existing!.id,
      );
      if (!mounted) return;
      final messenger = ScaffoldMessenger.of(context);
      Navigator.of(context).pop();
      widget.onSaved?.call();
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(const SnackBar(content: Text('Food entry deleted')));
    } on NutritionApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _isDeleting = false;
        _formError = e.message;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _isDeleting = false;
        _formError = 'Could not connect to server';
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final product = _product;
    final busy = _isSaving || _isDeleting;
    final calories = double.tryParse(_calories.text.trim()) ?? 0;
    final protein = double.tryParse(_protein.text.trim()) ?? 0;
    final carbs = double.tryParse(_carbs.text.trim()) ?? 0;
    final fats = double.tryParse(_fats.text.trim()) ?? 0;

    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: SingleChildScrollView(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 10, 20, 24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  width: 42,
                  height: 4,
                  decoration: BoxDecoration(
                    color: theme.colorScheme.outlineVariant,
                    borderRadius: BorderRadius.circular(4),
                  ),
                ),
              ),
              const SizedBox(height: 16),
              Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          _isEditing ? 'Edit food entry' : 'Log food',
                          style: theme.textTheme.headlineSmall?.copyWith(
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          _isEditing
                              ? 'Update the portion or nutrition values.'
                              : 'Scan a barcode or enter the nutrition label values.',
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        ),
                      ],
                    ),
                  ),
                  IconButton(
                    onPressed: busy ? null : () => Navigator.of(context).pop(),
                    tooltip: 'Close',
                    icon: const Icon(Icons.close),
                  ),
                ],
              ),
              const SizedBox(height: 14),

              if (_isLookingUp)
                const Padding(
                  padding: EdgeInsets.only(bottom: 12),
                  child: LinearProgressIndicator(
                    minHeight: 3,
                    color: AppColors.accent,
                  ),
                ),
              if (_lookupError != null) ...[
                _Banner(
                  icon: Icons.info_outline,
                  color: Colors.orange.shade800,
                  message: _lookupError!,
                  actionLabel: 'Retry',
                  onAction: () => _lookup(_barcode.text),
                ),
                const SizedBox(height: 12),
              ],
              if (product != null) ...[
                _ProductCard(product: product),
                const SizedBox(height: 14),
              ],

              _FormSection(
                icon: Icons.restaurant_outlined,
                title: 'Food details',
                children: [
                  TextField(
                    controller: _name,
                    textCapitalization: TextCapitalization.words,
                    decoration: _decoration(
                      context,
                      label: 'Food name',
                      hint: 'e.g. Greek yogurt',
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _brand,
                    textCapitalization: TextCapitalization.words,
                    decoration: _decoration(context, label: 'Brand (optional)'),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _barcode,
                          keyboardType: TextInputType.text,
                          textInputAction: TextInputAction.search,
                          onSubmitted: _lookup,
                          decoration:
                              _decoration(
                                context,
                                label: 'Barcode (optional)',
                                hint: 'EAN / UPC',
                              ).copyWith(
                                suffixIcon: IconButton(
                                  onPressed: _isLookingUp
                                      ? null
                                      : () => _lookup(_barcode.text),
                                  tooltip: 'Look up barcode',
                                  icon: const Icon(Icons.search, size: 20),
                                ),
                              ),
                        ),
                      ),
                      const SizedBox(width: 8),
                      IconButton.filledTonal(
                        onPressed: busy ? null : _scan,
                        style: IconButton.styleFrom(
                          backgroundColor: AppColors.accent.withValues(
                            alpha: 0.12,
                          ),
                          foregroundColor: AppColors.accent,
                          minimumSize: const Size(48, 48),
                        ),
                        tooltip: 'Scan barcode',
                        icon: const Icon(Icons.qr_code_scanner),
                      ),
                    ],
                  ),
                ],
              ),
              const SizedBox(height: 14),

              _FormSection(
                icon: Icons.schedule_outlined,
                title: 'Meal & serving',
                children: [
                  Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: mealTypeOptions.map((option) {
                      final selected = _mealType == option;
                      return ChoiceChip(
                        label: Text(mealTypeLabel(option)),
                        selected: selected,
                        showCheckmark: false,
                        selectedColor: AppColors.accent.withValues(alpha: 0.14),
                        side: BorderSide(
                          color: selected
                              ? AppColors.accent
                              : theme.dividerColor,
                        ),
                        labelStyle: TextStyle(
                          fontWeight: selected
                              ? FontWeight.bold
                              : FontWeight.normal,
                          color: selected
                              ? AppColors.accent
                              : theme.colorScheme.onSurface,
                        ),
                        onSelected: busy
                            ? null
                            : (_) => setState(() => _mealType = option),
                      );
                    }).toList(),
                  ),
                  const SizedBox(height: 12),
                  InkWell(
                    onTap: busy ? null : _pickDate,
                    borderRadius: BorderRadius.circular(12),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 12,
                        vertical: 14,
                      ),
                      decoration: BoxDecoration(
                        color: theme.colorScheme.surface,
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(color: theme.dividerColor),
                      ),
                      child: Row(
                        children: [
                          Icon(
                            Icons.calendar_today_outlined,
                            size: 18,
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              DateFormat('EEE, MMM d, y').format(_date),
                              style: theme.textTheme.bodyMedium,
                            ),
                          ),
                          Icon(
                            Icons.expand_more,
                            size: 20,
                            color: theme.colorScheme.onSurfaceVariant,
                          ),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _grams,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) => setState(_refreshProductNutrition),
                          decoration: _decoration(
                            context,
                            label: 'Serving size',
                            suffix: 'g',
                          ),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: TextField(
                          controller: _servings,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) => setState(_refreshProductNutrition),
                          decoration: _decoration(
                            context,
                            label: 'Servings',
                            suffix: '×',
                          ),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
              const SizedBox(height: 14),

              _FormSection(
                icon: Icons.local_fire_department_outlined,
                title: 'Nutrition',
                children: [
                  if (product != null)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 10),
                      child: Row(
                        children: [
                          Expanded(
                            child: Text(
                              _autoNutrition
                                  ? 'Calculated from ${product.per100g.calories.round()} kcal per 100 g'
                                  : 'Using manually edited nutrition values',
                              style: theme.textTheme.labelSmall?.copyWith(
                                color: theme.colorScheme.onSurfaceVariant,
                              ),
                            ),
                          ),
                          if (!_autoNutrition)
                            TextButton(
                              onPressed: () {
                                setState(() {
                                  _autoNutrition = true;
                                  _refreshProductNutrition();
                                });
                              },
                              child: const Text('Recalculate'),
                            ),
                        ],
                      ),
                    ),
                  TextField(
                    controller: _calories,
                    keyboardType: const TextInputType.numberWithOptions(
                      decimal: true,
                    ),
                    onChanged: (_) => setState(() => _autoNutrition = false),
                    decoration: _decoration(
                      context,
                      label: 'Calories',
                      suffix: 'kcal',
                    ),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _protein,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) =>
                              setState(() => _autoNutrition = false),
                          decoration: _decoration(
                            context,
                            label: 'Protein',
                            suffix: 'g',
                          ),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: TextField(
                          controller: _carbs,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) =>
                              setState(() => _autoNutrition = false),
                          decoration: _decoration(
                            context,
                            label: 'Carbs',
                            suffix: 'g',
                          ),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: TextField(
                          controller: _fats,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          onChanged: (_) =>
                              setState(() => _autoNutrition = false),
                          decoration: _decoration(
                            context,
                            label: 'Fats',
                            suffix: 'g',
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  Wrap(
                    spacing: 6,
                    runSpacing: 6,
                    children: [
                      _MacroPill(
                        label: 'kcal',
                        value: calories.round().toString(),
                        color: AppColors.accent,
                      ),
                      _MacroPill(
                        label: 'P',
                        value: '${protein.round()} g',
                        color: const Color(0xFF3F8CFF),
                      ),
                      _MacroPill(
                        label: 'C',
                        value: '${carbs.round()} g',
                        color: const Color(0xFF22A06B),
                      ),
                      _MacroPill(
                        label: 'F',
                        value: '${fats.round()} g',
                        color: const Color(0xFFF0A202),
                      ),
                    ],
                  ),
                ],
              ),

              if (_formError != null) ...[
                const SizedBox(height: 14),
                Text(
                  _formError!,
                  style: const TextStyle(color: Colors.red, fontSize: 13),
                  textAlign: TextAlign.center,
                ),
              ],
              const SizedBox(height: 18),
              FilledButton.icon(
                onPressed: busy ? null : _save,
                style: FilledButton.styleFrom(
                  backgroundColor: AppColors.accent,
                  foregroundColor: Colors.white,
                  padding: const EdgeInsets.symmetric(vertical: 15),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(14),
                  ),
                ),
                icon: _isSaving
                    ? const SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Colors.white,
                        ),
                      )
                    : Icon(_isEditing ? Icons.check : Icons.add),
                label: Text(
                  _isSaving
                      ? 'Saving…'
                      : (_isEditing ? 'Save changes' : 'Add to diary'),
                  style: const TextStyle(fontWeight: FontWeight.bold),
                ),
              ),
              if (_isEditing) ...[
                const SizedBox(height: 8),
                TextButton.icon(
                  onPressed: busy ? null : _delete,
                  style: TextButton.styleFrom(
                    foregroundColor: Colors.red.shade700,
                    padding: const EdgeInsets.symmetric(vertical: 12),
                  ),
                  icon: _isDeleting
                      ? SizedBox(
                          width: 16,
                          height: 16,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.red.shade700,
                          ),
                        )
                      : const Icon(Icons.delete_outline, size: 18),
                  label: Text(_isDeleting ? 'Deleting…' : 'Delete entry'),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

class _ProductCard extends StatelessWidget {
  const _ProductCard({required this.product});

  final BarcodeProduct product;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
        borderRadius: BorderRadius.circular(16),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          ClipRRect(
            borderRadius: BorderRadius.circular(10),
            child: product.imageUrl.isEmpty
                ? Container(
                    width: 64,
                    height: 64,
                    color: theme.colorScheme.surface,
                    child: Icon(
                      Icons.fastfood_outlined,
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  )
                : Image.network(
                    product.imageUrl,
                    width: 64,
                    height: 64,
                    fit: BoxFit.cover,
                    errorBuilder: (_, _, _) => Container(
                      width: 64,
                      height: 64,
                      color: theme.colorScheme.surface,
                      child: Icon(
                        Icons.fastfood_outlined,
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                  ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  product.name,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.bold,
                  ),
                ),
                if (product.brand.isNotEmpty) ...[
                  const SizedBox(height: 2),
                  Text(
                    product.brand,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodySmall?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                ],
                const SizedBox(height: 6),
                Text(
                  'Per 100 g: ${product.per100g.calories.round()} kcal · '
                  'P ${product.per100g.proteinG.round()}g · '
                  'C ${product.per100g.carbsG.round()}g · '
                  'F ${product.per100g.fatsG.round()}g',
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _MacroPill extends StatelessWidget {
  const _MacroPill({
    required this.label,
    required this.value,
    required this.color,
  });

  final String label;
  final String value;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 5),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.1),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Text(
        '$label $value',
        style: theme.textTheme.labelSmall?.copyWith(
          color: color,
          fontWeight: FontWeight.bold,
        ),
      ),
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({
    required this.icon,
    required this.color,
    required this.message,
    this.actionLabel,
    this.onAction,
  });

  final IconData icon;
  final Color color;
  final String message;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.fromLTRB(12, 10, 8, 10),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: color.withValues(alpha: 0.2)),
      ),
      child: Row(
        children: [
          Icon(icon, size: 18, color: color),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              message,
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurface,
              ),
            ),
          ),
          if (actionLabel != null && onAction != null)
            TextButton(onPressed: onAction, child: Text(actionLabel!)),
        ],
      ),
    );
  }
}

class _FormSection extends StatelessWidget {
  const _FormSection({
    required this.icon,
    required this.title,
    required this.children,
  });

  final IconData icon;
  final String title;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerHighest.withValues(alpha: 0.4),
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(icon, size: 18, color: AppColors.accent),
              const SizedBox(width: 7),
              Text(
                title,
                style: theme.textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.bold,
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          ...children,
        ],
      ),
    );
  }
}

InputDecoration _decoration(
  BuildContext context, {
  required String label,
  String? hint,
  String? suffix,
}) {
  final theme = Theme.of(context);
  return InputDecoration(
    labelText: label,
    hintText: hint,
    suffixText: suffix,
    isDense: true,
    filled: true,
    fillColor: theme.colorScheme.surface,
    contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 14),
    border: OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: BorderSide(color: theme.dividerColor),
    ),
    enabledBorder: OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: BorderSide(color: theme.dividerColor),
    ),
    focusedBorder: OutlineInputBorder(
      borderRadius: BorderRadius.circular(12),
      borderSide: const BorderSide(color: AppColors.accent, width: 1.4),
    ),
  );
}
