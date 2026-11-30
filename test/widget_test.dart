import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:valor/app/constants/app_colors.dart';
import 'package:valor/app/theme/app_theme.dart';
import 'package:valor/shared/widgets/valor_logo.dart';

void main() {
  test('AppTheme defines dark and light fashion themes', () {
    expect(AppTheme.fashionTheme.brightness, Brightness.dark);
    expect(AppTheme.lightFashionTheme.brightness, Brightness.light);
    expect(AppColors.secondary, AppTheme.gold);
  });

  testWidgets('ValorLogo renders inside MaterialApp', (tester) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(
          body: ValorLogo(size: 48),
        ),
      ),
    );

    expect(find.byType(ValorLogo), findsOneWidget);
  });
}
